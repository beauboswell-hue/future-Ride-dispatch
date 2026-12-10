import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';

const ORDER_ID_PATTERN = /\border_[A-Za-z0-9]{6,}\b/g;
const MAX_HISTORY_TURNS = 16;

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
 * Right-hand "Ask AI" dispatch assistant drawer.
 *
 * @arg {Array} messages            conversation (owned by the parent so it survives close/open)
 * @arg {Function} onMessagesChange (messages) => void
 * @arg {Function} onOpenOrder      (publicId) => void — highlight in grid + open details
 * @arg {Function} onClose
 * @arg {String} gridDate           optional YYYY-MM-DD the grid is showing
 */
export default class AiDispatchDrawerComponent extends Component {
    @service fetch;

    @tracked draft = '';
    @tracked isLoading = false;
    @tracked errorMessage = null;

    suggestions = SUGGESTIONS;
    scrollEl = null;
    inputEl = null;

    get messages() {
        return this.args.messages ?? [];
    }

    get hasMessages() {
        return this.messages.length > 0;
    }

    get canSend() {
        return !this.isLoading && this.draft.trim().length > 0;
    }

    setMessages(messages) {
        this.args.onMessagesChange?.(messages);
        this.scrollToBottom();
    }

    @action
    registerScroll(el) {
        this.scrollEl = el;
        this.scrollToBottom();
    }

    @action
    registerInput(el) {
        this.inputEl = el;
        el.focus();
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

    @action
    async send() {
        const text = this.draft.trim();
        if (!text || this.isLoading) {
            return;
        }

        // Plain-text history only; the API rebuilds tool context per request.
        const history = this.messages
            .filter((m) => !m.isError)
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

            this.setMessages([
                ...this.messages,
                {
                    id: `a-${Date.now()}`,
                    role: 'assistant',
                    content: reply,
                    html: renderAssistantMarkdown(reply),
                    orders: Array.isArray(response?.referenced_orders) ? response.referenced_orders : [],
                },
            ]);
        } catch (error) {
            this.errorMessage = error?.message || 'The assistant is unavailable right now.';
            this.setMessages([...this.messages, { id: `e-${Date.now()}`, role: 'assistant', isError: true, content: this.errorMessage }]);
        } finally {
            this.isLoading = false;
            this.inputEl?.focus();
        }
    }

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
}
