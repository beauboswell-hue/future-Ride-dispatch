import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';

const ORDER_ID_PATTERN = /\border_[A-Za-z0-9]{6,}\b/g;
const MAX_HISTORY_TURNS = 16;
const LISTEN_MAX_MS = 15000; // hard stop so iOS never leaves the mic hanging
const HOLD_THRESHOLD_MS = 350; // press longer than this = push-to-talk (release sends/stops)
const PREF_KEY = 'fleetops:ask-ai:prefs';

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

/**
 * A short, speakable summary: the reply's first sentence with Markdown and
 * order ids made pronounceable, capped for brevity.
 */
export function speechSummary(text) {
    const plain = String(text ?? '')
        .replace(/`([^`]+)`/g, '$1')
        .replace(/\*\*?([^*]+)\*\*?/g, '$1')
        .replace(/^\s*([-*•]|\d+[.)])\s+/gm, '')
        .replace(/\border_([A-Za-z0-9]{4})[A-Za-z0-9]*/g, 'order $1')
        .replace(/\s+/g, ' ')
        .trim();
    const first = plain.match(/^(.+?[.!?])(\s|$)/)?.[1] ?? plain;
    return first.length > 220 ? `${first.slice(0, 217)}…` : first;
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
    @tracked voiceError = null;
    @tracked speakReplies = false;
    @tracked autoSend = false;

    suggestions = SUGGESTIONS;
    scrollEl = null;
    inputEl = null;
    recognition = null;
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
        if (this.canSpeak) {
            window.speechSynthesis.cancel();
        }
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

    get canListen() {
        return Boolean(this.SpeechRecognitionImpl);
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
        if (!this.canListen || this.isLoading) return;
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
            this.isListening ? this.stopListening() : this.startListening();
        }
    }

    startListening() {
        const Impl = this.SpeechRecognitionImpl;
        if (!Impl) return;

        if (this.canSpeak) {
            window.speechSynthesis.cancel(); // don't transcribe our own voice
        }

        const recognition = new Impl();
        recognition.continuous = false;
        recognition.interimResults = true;
        recognition.lang = 'en-US';
        recognition.maxAlternatives = 1;

        this.baseDraft = this.draft.trim();
        this.finalTranscript = '';
        this.voiceError = null;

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
        window.speechSynthesis.cancel();
        if (this.speakReplies) {
            // Speaking from inside the tap unlocks audio on iOS for later replies.
            this.speak('Voice replies on.');
        }
    }

    speak(text) {
        if (!this.speakReplies || !this.canSpeak) return;
        const summary = speechSummary(text);
        if (!summary) return;
        const synth = window.speechSynthesis;
        synth.cancel();
        const utterance = new window.SpeechSynthesisUtterance(summary);
        utterance.lang = 'en-US';
        utterance.rate = 1.05;
        const voice = synth.getVoices().find((v) => v.lang === 'en-US' && v.localService) || synth.getVoices().find((v) => v.lang?.startsWith('en'));
        if (voice) {
            utterance.voice = voice;
        }
        synth.speak(utterance);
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
