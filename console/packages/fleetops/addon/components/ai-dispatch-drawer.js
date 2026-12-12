import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';

const INPUT_MAX_HEIGHT = 180; // px; composer textarea stops growing here and scrolls

const ORDER_ID_PATTERN = /\border_[A-Za-z0-9]{6,}\b/g;
const MAX_HISTORY_TURNS = 16;
const LISTEN_MAX_MS = 15000; // hard stop so iOS never leaves the mic hanging
const HOLD_THRESHOLD_MS = 350; // press longer than this = push-to-talk (release sends/stops)
const PREF_KEY = 'fleetops:ask-ai:prefs';

// Self-hosted whisper.cpp fallback (open-source Chromium, Brave, Firefox): used when the
// browser has no Web Speech API, or its recognizer reports one of these errors. Brave and
// Chromium expose webkitSpeechRecognition but fail with 'network' (no Google speech key).
const NATIVE_FALLBACK_ERRORS = new Set(['network', 'service-not-allowed']);
const RECORD_MAX_MS = 30000;
const MIN_CLIP_BYTES = 1000;
const RECORDER_MIME_TYPES = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/webm', 'audio/ogg', 'audio/mp4'];
// Module scope so the decision survives closing/reopening the drawer (until a page reload).
let nativeSpeechBroken = false;

function pickRecorderMimeType() {
    const MR = typeof window !== 'undefined' ? window.MediaRecorder : null;
    if (!MR || typeof MR.isTypeSupported !== 'function') return '';
    return RECORDER_MIME_TYPES.find((type) => MR.isTypeSupported(type)) ?? '';
}

function extensionForMime(mime = '') {
    if (mime.includes('ogg')) return 'ogg';
    if (mime.includes('mp4')) return 'mp4';
    if (mime.includes('wav')) return 'wav';
    return 'webm';
}

const SUGGESTIONS = ['What is unassigned today?', 'Which trips are in progress right now?', 'Show driver status for today', "List tomorrow's unassigned pickups"];

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Render a small, safe Markdown subset (bold, italics, inline code, bullet and
 * numbered lists, paragraphs). Input is HTML-escaped first; order public_ids
 * become buttons handled by a delegated click listener.
 */
export function renderAssistantMarkdown(text) {
    const inline = (line) =>
        escapeHtml(line)
            .replace(/`([^`]+)`/g, '<code class="ai-dispatch-code">$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>')
            .replace(ORDER_ID_PATTERN, (id) => `<button type="button" class="ai-dispatch-order-link" data-order-id="${id}" title="Open ${id} in Dispatch">${id}</button>`);

    const out = [];
    let list = null;
    const closeList = () => {
        if (list) {
            out.push(`</${list}>`);
            list = null;
        }
    };

    for (const raw of String(text ?? '').split(/\r?\n/)) {
        const line = raw.trimEnd();
        const bullet = line.match(/^\s*[-*•]\s+(.*)$/);
        const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/);

        if (bullet || numbered) {
            const type = bullet ? 'ul' : 'ol';
            if (list !== type) {
                closeList();
                out.push(`<${type}>`);
                list = type;
            }
            out.push(`<li>${inline((bullet || numbered)[1])}</li>`);
        } else if (line.trim() === '') {
            closeList();
        } else {
            closeList();
            out.push(`<p>${inline(line.replace(/^#+\s*/, ''))}</p>`);
        }
    }
    closeList();

    return htmlSafe(out.join(''));
}

/** Longest text handed to one SpeechSynthesisUtterance. Android Chrome drops long ones. */
const SPEECH_CHUNK_MAX = 200;

/**
 * Markdown to plain, speakable text. Paragraphs, headings and list items each
 * end up on their own line so they can be spoken as separate chunks.
 */
export function speechPlainText(text) {
    return String(text ?? '')
        .replace(/\r\n?/g, '\n')
        .replace(/```[^\n]*\n?([\s\S]*?)```/g, '$1') // fenced code: keep the contents
        .replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1') // images
        .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1') // [label](url)
        .replace(/<(https?:\/\/[^>]+)>/g, 'link')
        .replace(/https?:\/\/\S+/g, 'link')
        .replace(/`+([^`]*)`+/g, '$1')
        .replace(/^\s{0,3}#{1,6}\s*(.*?)\s*#*\s*$/gm, '$1') // headings
        .replace(/^\s{0,3}>\s?/gm, '') // blockquotes
        .replace(/^\s*([-*_])(\s*\1){2,}\s*$/gm, '') // horizontal rules
        .replace(/^\s*(?:[-*+•]|\d+[.)])\s+/gm, '') // bullet / numbered list markers
        .replace(/(\*\*|__)(.+?)\1/g, '$2') // bold
        .replace(/(^|[^\w*])\*(?!\s)([^*\n]+?)\*(?!\w)/g, '$1$2') // *italic*
        .replace(/(^|[^\w_])_(?!\s)([^_\n]+?)_(?!\w)/g, '$1$2') // _italic_
        .replace(/~~(.+?)~~/g, '$1')
        .replace(/[*#`]/g, '') // stray Markdown symbols
        .replace(/\border_([A-Za-z0-9]{4})[A-Za-z0-9]*/g, 'order $1')
        .split('\n')
        .map((line) => line.replace(/\s+/g, ' ').trim())
        .filter(Boolean)
        .join('\n');
}

/** Split one over-long sentence at commas/semicolons, then at word boundaries. */
function splitLongSentence(sentence, max) {
    if (sentence.length <= max) return [sentence];
    const out = [];
    let current = '';
    const push = () => {
        if (current) out.push(current);
        current = '';
    };
    for (const clause of sentence.replace(/([,;:—–])\s+/g, '$1\n').split('\n')) {
        if (clause.length > max) {
            push();
            for (const word of clause.split(' ')) {
                if (word.length > max) {
                    push();
                    for (let i = 0; i < word.length; i += max) out.push(word.slice(i, i + max));
                } else if (current && current.length + 1 + word.length > max) {
                    push();
                    current = word;
                } else {
                    current = current ? `${current} ${word}` : word;
                }
            }
            push();
        } else if (current && current.length + 1 + clause.length > max) {
            push();
            current = clause;
        } else {
            current = current ? `${current} ${clause}` : clause;
        }
    }
    push();
    return out;
}

/**
 * The whole reply as plain-text chunks of at most `max` characters, split at
 * paragraph and sentence boundaries, for sequential SpeechSynthesisUtterances.
 */
export function speechChunks(text, max = SPEECH_CHUNK_MAX) {
    const chunks = [];
    for (const paragraph of speechPlainText(text).split('\n')) {
        // Break only where end punctuation is followed by whitespace, so $12.50 and 9.5 stay whole.
        const sentences = paragraph.replace(/([.!?…]+["')\]]*)\s+/g, '$1\n').split('\n');
        let current = '';
        for (const sentence of sentences.map((s) => s.trim()).filter(Boolean)) {
            for (const piece of splitLongSentence(sentence, max)) {
                if (current && current.length + 1 + piece.length > max) {
                    chunks.push(current);
                    current = piece;
                } else {
                    current = current ? `${current} ${piece}` : piece;
                }
            }
        }
        if (current) chunks.push(current);
    }
    return chunks;
}

function readPrefs() {
    try {
        return JSON.parse(window.localStorage.getItem(PREF_KEY) || '{}') || {};
    } catch {
        return {};
    }
}

function writePrefs(prefs) {
    try {
        window.localStorage.setItem(PREF_KEY, JSON.stringify(prefs));
    } catch {
        // storage unavailable (private mode) — preferences just won't persist
    }
}

/**
 * Right-hand "Ask AI" dispatch assistant drawer.
 *
 * @arg {Array} messages            conversation (owned by the parent so it survives close/open)
 * @arg {Function} onMessagesChange (messages) => void
 * @arg {Function} onOpenOrder      (publicId) => void — highlight in grid + open details
 * @arg {Function} onActionExecuted ({ message, order_public_id, date }) => void — refresh grid
 * @arg {Function} onClose
 * @arg {String} gridDate           optional YYYY-MM-DD the grid is showing
 */
export default class AiDispatchDrawerComponent extends Component {
    @service fetch;

    @tracked draft = '';
    @tracked isLoading = false;
    @tracked errorMessage = null;

    // voice
    @tracked isListening = false;
    @tracked isTranscribing = false;
    @tracked voiceMode = null; // 'native' (Web Speech API) | 'recorder' (whisper.cpp fallback)
    @tracked voiceError = null;
    @tracked speakReplies = false;
    @tracked autoSend = false;

    suggestions = SUGGESTIONS;
    scrollEl = null;
    inputEl = null;
    recognition = null;
    recorder = null;
    recorderAborted = false;
    fallbackPending = false;
    listenTimer = null;
    pressStartedAt = 0;
    baseDraft = '';
    finalTranscript = '';

    constructor() {
        super(...arguments);
        const prefs = readPrefs();
        this.speakReplies = Boolean(prefs.speakReplies) && this.canSpeak;
        this.autoSend = Boolean(prefs.autoSend);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.stopListening(true);
        this.stopSpeaking();
    }

    // ------------------------------------------------------------ getters

    get messages() {
        return this.args.messages ?? [];
    }

    get hasMessages() {
        return this.messages.length > 0;
    }

    get canSend() {
        return !this.isLoading && this.draft.trim().length > 0;
    }

    get SpeechRecognitionImpl() {
        return typeof window !== 'undefined' ? window.SpeechRecognition || window.webkitSpeechRecognition || null : null;
    }

    get canRecord() {
        return typeof window !== 'undefined' && typeof window.MediaRecorder === 'function' && typeof navigator?.mediaDevices?.getUserMedia === 'function';
    }

    get useNativeSpeech() {
        return Boolean(this.SpeechRecognitionImpl) && !nativeSpeechBroken;
    }

    get canListen() {
        return Boolean(this.SpeechRecognitionImpl) || this.canRecord;
    }

    get isRecording() {
        return this.isListening && this.voiceMode === 'recorder';
    }

    // Status line for the whisper fallback only; the native path keeps its original UI.
    get voiceStatus() {
        if (this.isTranscribing) return 'Transcribing…';
        if (this.isRecording) return 'Listening… tap the mic to stop.';
        return null;
    }

    get inputPlaceholder() {
        if (this.isTranscribing) return 'Transcribing…';
        return this.isListening ? 'Listening…' : 'Ask, book a trip, assign a driver…';
    }

    get inputDisabled() {
        return this.isLoading || this.isTranscribing;
    }

    get micTitle() {
        if (this.isTranscribing) return 'Transcribing…';
        return this.isListening ? 'Stop listening' : 'Tap to talk, or hold and release';
    }

    get canSpeak() {
        return typeof window !== 'undefined' && 'speechSynthesis' in window && typeof window.SpeechSynthesisUtterance === 'function';
    }

    // ------------------------------------------------------------ plumbing

    setMessages(messages) {
        this.args.onMessagesChange?.(messages);
        this.scrollToBottom();
    }

    updateMessage(id, changes) {
        this.setMessages(this.messages.map((m) => (m.id === id ? { ...m, ...changes } : m)));
    }

    savePrefs() {
        writePrefs({ speakReplies: this.speakReplies, autoSend: this.autoSend });
    }

    @action
    registerScroll(el) {
        this.scrollEl = el;
        this.scrollToBottom();
    }

    @action
    registerInput(el) {
        this.inputEl = el;
        this.autoResizeInput();
        // Don't pop the keyboard open on phones; focus only with a real pointer.
        if (window.matchMedia?.('(pointer: fine)').matches) {
            el.focus();
        }
    }

    scrollToBottom() {
        requestAnimationFrame(() => {
            if (this.scrollEl) {
                this.scrollEl.scrollTop = this.scrollEl.scrollHeight;
            }
        });
    }

    @action
    updateDraft(event) {
        this.draft = event.target.value;
        this.autoResizeInput();
    }

    // Chat-style composer: grow with the text up to INPUT_MAX_HEIGHT, then scroll.
    // Also runs via {{did-update}} whenever draft changes in code (voice, send reset).
    @action
    autoResizeInput() {
        const el = this.inputEl;
        if (!el) return;
        el.style.height = 'auto';
        const border = el.offsetHeight - el.clientHeight;
        const full = el.scrollHeight + border;
        el.style.height = `${Math.min(full, INPUT_MAX_HEIGHT)}px`;
        el.style.overflowY = full > INPUT_MAX_HEIGHT ? 'auto' : 'hidden';
    }

    @action
    onInputPaste() {
        // The pasted text lands after this event; measure on the next frame.
        requestAnimationFrame(() => this.autoResizeInput());
    }

    @action
    onInputKeydown(event) {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            this.send();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            this.args.onClose?.();
        }
    }

    @action
    preventAndSend(event) {
        event?.preventDefault?.();
        this.send();
    }

    @action
    useSuggestion(text) {
        this.draft = text;
        this.send();
    }

    @action
    clearConversation() {
        this.errorMessage = null;
        this.setMessages([]);
        this.inputEl?.focus();
    }

    // ------------------------------------------------------------ chat

    @action
    async send() {
        const text = this.draft.trim();
        if (!text || this.isLoading) {
            return;
        }
        this.stopListening(true);

        // Plain-text history only; the API rebuilds tool context per request.
        const history = this.messages
            .filter((m) => !m.isError && !m.isSystem)
            .slice(-MAX_HISTORY_TURNS)
            .map((m) => ({ role: m.role, content: m.content }));

        const userMessage = { id: `u-${Date.now()}`, role: 'user', content: text };
        this.draft = '';
        this.errorMessage = null;
        this.isLoading = true;
        this.setMessages([...this.messages, userMessage]);

        try {
            const payload = { message: text, history };
            if (this.args.gridDate) {
                payload.context = { date: this.args.gridDate };
            }
            const response = await this.fetch.post('ai-dispatch/chat', payload);
            const reply = response?.reply || 'No response.';
            const actions = (Array.isArray(response?.pending_actions) ? response.pending_actions : []).map((a) => ({ ...a, state: 'pending' }));

            this.setMessages([
                ...this.messages,
                {
                    id: `a-${Date.now()}`,
                    role: 'assistant',
                    content: reply,
                    html: renderAssistantMarkdown(reply),
                    orders: Array.isArray(response?.referenced_orders) ? response.referenced_orders : [],
                    actions,
                },
            ]);
            this.speak(reply);
        } catch (error) {
            this.errorMessage = error?.message || 'The assistant is unavailable right now.';
            this.setMessages([...this.messages, { id: `e-${Date.now()}`, role: 'assistant', isError: true, content: this.errorMessage }]);
        } finally {
            this.isLoading = false;
            if (window.matchMedia?.('(pointer: fine)').matches) {
                this.inputEl?.focus();
            }
        }
    }

    // ------------------------------------------------------------ pending actions

    patchAction(messageId, actionId, changes) {
        const msg = this.messages.find((m) => m.id === messageId);
        if (!msg) return;
        this.updateMessage(messageId, {
            actions: (msg.actions || []).map((a) => (a.id === actionId ? { ...a, ...changes } : a)),
        });
    }

    @action
    isExpired(pending) {
        return pending.state === 'pending' && pending.expires_at && new Date(pending.expires_at).getTime() < Date.now();
    }

    @action
    async approveAction(message, pending) {
        if (pending.state !== 'pending' || this.isExpired(pending)) {
            return;
        }
        this.patchAction(message.id, pending.id, { state: 'executing', error: null });

        try {
            const result = await this.fetch.post('ai/dispatch-assistant/confirm', { pending_action_id: pending.id, decision: 'approve' });
            this.patchAction(message.id, pending.id, { state: 'done', result: result?.message || 'Done.', resultOrderId: result?.order_public_id || pending.order_public_id || null });
            this.speak(result?.message || 'Done.');
            this.args.onActionExecuted?.(result || {});
        } catch (error) {
            const msg = error?.message || 'The action failed.';
            // Expired/used actions can't be retried; everything else can be prepared again by asking.
            this.patchAction(message.id, pending.id, { state: 'error', error: msg });
        }
    }

    @action
    async cancelAction(message, pending) {
        if (pending.state !== 'pending') {
            return;
        }
        this.patchAction(message.id, pending.id, { state: 'canceled' });
        try {
            await this.fetch.post('ai/dispatch-assistant/confirm', { pending_action_id: pending.id, decision: 'cancel' });
        } catch {
            // Discarding is best-effort; the server expires it anyway.
        }
    }

    // ------------------------------------------------------------ voice input

    @action
    onMicPointerDown(event) {
        if (!this.canListen || this.isLoading || this.isTranscribing) return;
        event.preventDefault(); // keep focus/keyboard from jumping on mobile
        this.pressStartedAt = Date.now();
        if (this.isListening) {
            this.stopListening();
        } else {
            this.startListening();
        }
    }

    @action
    onMicPointerUp() {
        // Held like a walkie-talkie: releasing ends the utterance.
        if (this.isListening && this.pressStartedAt && Date.now() - this.pressStartedAt > HOLD_THRESHOLD_MS) {
            this.stopListening();
        }
        this.pressStartedAt = 0;
    }

    @action
    onMicKeydown(event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            if (this.isTranscribing) return;
            this.isListening ? this.stopListening() : this.startListening();
        }
    }

    startListening() {
        if (this.useNativeSpeech) {
            this.startNativeListening();
        } else if (this.canRecord) {
            this.startRecording();
        }
    }

    startNativeListening() {
        const Impl = this.SpeechRecognitionImpl;
        if (!Impl) return;

        this.stopSpeaking(); // don't transcribe our own voice

        const recognition = new Impl();
        recognition.continuous = false;
        recognition.interimResults = true;
        recognition.lang = 'en-US';
        recognition.maxAlternatives = 1;

        this.baseDraft = this.draft.trim();
        this.finalTranscript = '';
        this.voiceError = null;
        this.fallbackPending = false;
        this.voiceMode = 'native';

        recognition.onresult = (event) => {
            let interim = '';
            for (let i = event.resultIndex; i < event.results.length; i++) {
                const chunk = event.results[i][0]?.transcript ?? '';
                if (event.results[i].isFinal) {
                    this.finalTranscript += chunk;
                } else {
                    interim += chunk;
                }
            }
            const spoken = `${this.finalTranscript}${interim}`.trim();
            this.draft = [this.baseDraft, spoken].filter(Boolean).join(' ');
        };

        recognition.onerror = (event) => {
            const code = event?.error;
            if (NATIVE_FALLBACK_ERRORS.has(code) && this.canRecord) {
                // No usable speech service in this browser: switch to whisper.cpp (in onend).
                nativeSpeechBroken = true;
                this.fallbackPending = true;
                return;
            }
            if (code === 'not-allowed' || code === 'service-not-allowed') {
                this.voiceError = 'Microphone access is blocked. Allow it in your browser settings.';
            } else if (code === 'audio-capture') {
                this.voiceError = 'No microphone was found.';
            } else if (code === 'network') {
                this.voiceError = 'Speech recognition needs a network connection.';
            } else if (code !== 'no-speech' && code !== 'aborted') {
                this.voiceError = 'Voice input stopped unexpectedly.';
            }
        };

        recognition.onend = () => {
            const heardSomething = this.finalTranscript.trim().length > 0;
            this.cleanupRecognition();
            if (this.fallbackPending) {
                this.fallbackPending = false;
                this.startRecording();
                return;
            }
            if (heardSomething && this.autoSend && this.draft.trim()) {
                this.send();
            } else if (window.matchMedia?.('(pointer: fine)').matches) {
                this.inputEl?.focus();
            }
        };

        try {
            recognition.start();
            this.recognition = recognition;
            this.isListening = true;
            this.listenTimer = setTimeout(() => this.stopListening(), LISTEN_MAX_MS);
        } catch {
            this.voiceError = 'Voice input could not start. Try again.';
            this.cleanupRecognition();
        }
    }

    stopListening(abort = false) {
        if (this.voiceMode === 'recorder') {
            this.stopRecording(abort);
            return;
        }
        const recognition = this.recognition;
        if (!recognition) return;
        try {
            abort ? recognition.abort() : recognition.stop();
        } catch {
            this.cleanupRecognition();
        }
        if (abort) {
            this.cleanupRecognition();
        }
    }

    cleanupRecognition() {
        clearTimeout(this.listenTimer);
        this.listenTimer = null;
        if (this.recognition) {
            this.recognition.onresult = null;
            this.recognition.onerror = null;
            this.recognition.onend = null;
        }
        this.recognition = null;
        this.isListening = false;
        if (this.voiceMode === 'native') {
            this.voiceMode = null;
        }
    }

    // ------------------------------------------------------------ whisper.cpp fallback

    async startRecording() {
        if (!this.canRecord || this.recorder || this.isTranscribing) return;

        this.stopSpeaking(); // don't record our own voice

        this.voiceMode = 'recorder';
        this.voiceError = null;
        this.baseDraft = this.draft.trim();
        this.recorderAborted = false;
        this.isListening = true; // show "Listening" while the permission prompt is up

        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (error) {
            this.isListening = false;
            this.voiceMode = null;
            const name = error?.name;
            if (name === 'NotAllowedError' || name === 'SecurityError') {
                this.voiceError = 'Microphone access is blocked. Allow it in your browser settings.';
            } else if (name === 'NotFoundError' || name === 'OverconstrainedError') {
                this.voiceError = 'No microphone was found.';
            } else {
                this.voiceError = 'Voice input could not start. Try again.';
            }
            return;
        }

        const stopTracks = () => stream.getTracks().forEach((track) => track.stop());

        // Cancelled (tap again / drawer closed / message sent) while the prompt was open.
        if (!this.isListening || this.isDestroying || this.isDestroyed) {
            stopTracks();
            if (!this.isDestroying && !this.isDestroyed) this.voiceMode = null;
            return;
        }

        const mimeType = pickRecorderMimeType();
        let recorder;
        try {
            recorder = mimeType ? new window.MediaRecorder(stream, { mimeType }) : new window.MediaRecorder(stream);
        } catch {
            stopTracks();
            this.isListening = false;
            this.voiceMode = null;
            this.voiceError = 'Voice input could not start. Try again.';
            return;
        }

        const chunks = [];
        recorder.ondataavailable = (event) => {
            if (event.data && event.data.size > 0) chunks.push(event.data);
        };
        recorder.onstop = () => {
            stopTracks();
            clearTimeout(this.listenTimer);
            this.listenTimer = null;
            const discard = this.recorderAborted || this.isDestroying || this.isDestroyed;
            this.recorder = null;
            this.recorderAborted = false;
            if (this.isDestroying || this.isDestroyed) return;
            this.isListening = false;
            if (discard) {
                this.voiceMode = null;
                return;
            }
            const type = recorder.mimeType || mimeType || 'audio/webm';
            this.transcribeClip(new Blob(chunks, { type }));
        };
        recorder.onerror = () => {
            this.recorderAborted = true;
            if (!this.isDestroying && !this.isDestroyed) {
                this.voiceError = 'Recording stopped unexpectedly.';
            }
        };

        try {
            recorder.start();
        } catch {
            stopTracks();
            this.isListening = false;
            this.voiceMode = null;
            this.voiceError = 'Voice input could not start. Try again.';
            return;
        }
        this.recorder = recorder;
        this.listenTimer = setTimeout(() => this.stopListening(), RECORD_MAX_MS);
    }

    stopRecording(abort = false) {
        const recorder = this.recorder;
        if (!recorder) {
            // Still waiting on the permission prompt: startRecording() sees this and bails.
            if (this.isListening) {
                this.isListening = false;
                if (!this.isTranscribing) this.voiceMode = null;
            }
            return;
        }
        this.recorderAborted = abort;
        try {
            if (recorder.state !== 'inactive') {
                recorder.stop(); // fires onstop → transcribeClip()
                return;
            }
        } catch {
            // fall through to manual cleanup
        }
        recorder.onstop?.();
    }

    async transcribeClip(blob) {
        if (!blob || blob.size < MIN_CLIP_BYTES) {
            this.voiceMode = null;
            this.voiceError = "Didn't catch that. Try again.";
            return;
        }

        this.isTranscribing = true;
        try {
            const body = new FormData();
            body.append('audio', blob, `voice.${extensionForMime(blob.type)}`);

            // fetch.request() forces a JSON Content-Type; multipart needs the browser to set it.
            const headers = this.fetch.getHeaders();
            delete headers['Content-Type'];
            headers.Accept = 'application/json';

            const response = await fetch(`${this.fetch.host}/api/v1/ai/transcribe`, {
                method: 'POST',
                mode: 'cors',
                credentials: this.fetch.credentials ?? 'include',
                headers,
                body,
            });
            const json = await response.json().catch(() => ({}));
            if (this.isDestroying || this.isDestroyed) return;

            if (!response.ok) {
                const message = json?.error || (Array.isArray(json?.errors) ? json.errors[0] : null);
                this.voiceError = response.status === 429 ? 'Too many voice requests. Wait a moment and try again.' : message || 'Could not transcribe that recording.';
                return;
            }

            const text = String(json?.text ?? '').trim();
            if (!text) {
                this.voiceError = "Didn't catch any speech. Try again.";
                return;
            }

            this.draft = [this.baseDraft, text].filter(Boolean).join(' ');
            this.isTranscribing = false;
            if (this.autoSend && this.draft.trim()) {
                this.send();
            } else {
                this.inputEl?.focus();
            }
        } catch {
            if (!this.isDestroying && !this.isDestroyed) {
                this.voiceError = 'Voice transcription failed. Check your connection and try again.';
            }
        } finally {
            if (!this.isDestroying && !this.isDestroyed) {
                this.isTranscribing = false;
                this.voiceMode = null;
            }
        }
    }

    @action
    toggleAutoSend() {
        this.autoSend = !this.autoSend;
        this.savePrefs();
    }

    // ------------------------------------------------------------ voice replies

    @action
    toggleSpeakReplies() {
        if (!this.canSpeak) return;
        this.speakReplies = !this.speakReplies;
        this.savePrefs();
        this.stopSpeaking();
        if (this.speakReplies) {
            // Speaking from inside the tap unlocks audio on iOS for later replies.
            this.speak('Voice replies on.');
        }
    }

    /** Bumped on every new reply or stop, so callbacks from an older queue do nothing. */
    speechRun = 0;

    /** Stop speaking now and drop any chunks still queued. */
    stopSpeaking() {
        this.speechRun++;
        if (this.canSpeak) {
            window.speechSynthesis.cancel();
        }
    }

    /**
     * Read the whole reply aloud. The text is spoken as a queue of short
     * utterances, each started from the previous one's onend: Android Chrome
     * silently drops long utterances, and desktop Chrome cuts off after ~15 s.
     */
    speak(text) {
        if (!this.speakReplies || !this.canSpeak) return;
        const chunks = speechChunks(text);
        this.stopSpeaking();
        if (!chunks.length) return;

        const synth = window.speechSynthesis;
        const run = this.speechRun;
        const voices = synth.getVoices();
        const voice = voices.find((v) => v.lang === 'en-US' && v.localService) || voices.find((v) => v.lang?.startsWith('en'));

        const speakChunk = (index) => {
            if (run !== this.speechRun || !this.speakReplies || index >= chunks.length) return;
            const utterance = new window.SpeechSynthesisUtterance(chunks[index]);
            utterance.lang = 'en-US';
            utterance.rate = 1.05;
            if (voice) {
                utterance.voice = voice;
            }
            let advanced = false;
            const next = () => {
                if (advanced) return;
                advanced = true;
                speakChunk(index + 1);
            };
            utterance.onend = next;
            utterance.onerror = (event) => {
                // cancel() reports 'interrupted'/'canceled': that's a stop, not a skip.
                if (event?.error !== 'interrupted' && event?.error !== 'canceled') next();
            };
            synth.speak(utterance);
        };
        speakChunk(0);
    }

    // ------------------------------------------------------------ order links

    /** Delegated click handler for order links rendered inside assistant HTML. */
    @action
    onMessageClick(event) {
        const link = event.target.closest?.('[data-order-id]');
        if (link) {
            event.preventDefault();
            this.openOrder(link.dataset.orderId);
        }
    }

    @action
    openOrder(publicId) {
        if (publicId) {
            this.args.onOpenOrder?.(publicId);
        }
    }

    @action
    formatTime(iso, fallback) {
        if (fallback) {
            return fallback;
        }
        const d = iso ? new Date(iso) : null;
        return d && !isNaN(d.getTime()) ? d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '--';
    }

    @action
    statusLabel(status) {
        return String(status || 'unknown').replace(/_/g, ' ');
    }

    @action
    actionIcon(type) {
        return { create_order: 'calendar-plus', assign_driver: 'id-card', update_order_status: 'arrows-rotate' }[type] || 'bolt';
    }
}
