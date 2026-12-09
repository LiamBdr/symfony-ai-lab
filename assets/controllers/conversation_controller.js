import { Controller } from '@hotwired/stimulus';
import { marked } from 'marked';
import DOMPurify from 'dompurify';

const MAX_BUBBLES = 25;
const HIDDEN_DISCONNECT_DELAY_MS = 120_000;
const TYPING_TIMEOUT_MS = 90_000;
const DEFAULT_RETRY_SECONDS = 5;
const STREAM_REOPEN_DELAY_MS = 5_000;
const NEAR_BOTTOM_PX = 80;

export default class extends Controller {
    static targets = ['scroller', 'list', 'typing', 'status', 'input', 'counter', 'send', 'reset', 'feedback', 'agentTemplate', 'visitorTemplate'];

    static values = {
        hubUrl: String,
        lastEventId: String,
        epoch: Number,
        status: String,
        statusLabels: Object,
        messageUrl: String,
        resetUrl: String,
        csrfToken: String,
        maxLength: Number,
    };

    connect() {
        this.lastEventId = this.lastEventIdValue;
        this.epoch = this.epochValue;
        this.conversationStatus = this.statusValue;
        this.connected = true;
        this.handleVisibilityChange = this.handleVisibilityChange.bind(this);

        this.agentBubbles().forEach((bubble) => this.renderAgentText(bubble, bubble.querySelector('[data-role="text"]').textContent));
        if (!this.typingTarget.classList.contains('hidden')) {
            this.armTypingTimeout();
        }
        this.updateCounter();
        this.scrollToBottom(true);

        if ('offline' === this.conversationStatus) {
            this.renderStatus();
            return;
        }

        document.addEventListener('visibilitychange', this.handleVisibilityChange);
        this.openStream();
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.handleVisibilityChange);
        clearTimeout(this.hiddenTimer);
        clearTimeout(this.reopenTimer);
        clearTimeout(this.typingTimer);
        this.closeStream();
    }

    openStream() {
        const url = new URL(this.hubUrlValue, window.location.href);
        if (this.lastEventId) {
            url.searchParams.append('last_event_id', this.lastEventId);
        }

        this.source = new EventSource(url);
        this.source.addEventListener('open', () => this.setConnected(true));
        this.source.addEventListener('error', () => {
            this.setConnected(false);
            if (EventSource.CLOSED === this.source?.readyState) {
                this.scheduleReopen();
            }
        });
        ['visitor', 'typing', 'message', 'status', 'reset'].forEach((type) => {
            this.source.addEventListener(type, (event) => this.receive(type, event));
        });
    }

    scheduleReopen() {
        clearTimeout(this.reopenTimer);
        this.reopenTimer = setTimeout(() => {
            this.closeStream();
            this.openStream();
        }, STREAM_REOPEN_DELAY_MS);
    }

    closeStream() {
        this.source?.close();
        this.source = null;
    }

    handleVisibilityChange() {
        if (document.hidden) {
            this.hiddenTimer = setTimeout(() => {
                clearTimeout(this.reopenTimer);
                this.closeStream();
                this.closedWhileHidden = true;
            }, HIDDEN_DISCONNECT_DELAY_MS);
            return;
        }

        clearTimeout(this.hiddenTimer);
        if (this.closedWhileHidden) {
            window.location.reload();
        }
    }

    receive(type, event) {
        if (event.lastEventId) {
            this.lastEventId = event.lastEventId;
        }

        let data;
        try {
            data = JSON.parse(event.data);
        } catch {
            return;
        }

        if ('number' !== typeof data.epoch || data.epoch < this.epoch) {
            return;
        }
        this.epoch = data.epoch;

        switch (type) {
            case 'visitor':
                this.upsert(data.entry);
                break;
            case 'typing':
                this.showTyping(data.label);
                break;
            case 'message':
                this.hideTyping();
                this.upsert(data.entry);
                break;
            case 'status':
                this.conversationStatus = data.status;
                this.renderStatus();
                if ('running' !== data.status) {
                    this.hideTyping();
                }
                break;
            case 'reset':
                this.hideTyping();
                this.clearConversation();
                this.showFeedback(`Conversation réinitialisée par ${data.requestedBy}.`);
                break;
        }
    }

    upsert(entry) {
        const stickToBottom = this.isNearBottom();
        const isVisitor = 'visitor' === entry.author;
        let bubble = this.findBubble(entry.id);
        if (!bubble) {
            const template = isVisitor ? this.visitorTemplateTarget : this.agentTemplateTarget;
            bubble = template.content.firstElementChild.cloneNode(true);
            bubble.dataset.entryId = entry.id;
            this.append(bubble);
        }

        bubble.querySelector('[data-role="label"]').textContent = entry.label;
        if (isVisitor) {
            bubble.querySelector('[data-role="text"]').textContent = entry.text;
        } else {
            bubble.dataset.author = entry.author;
            this.renderAgentText(bubble, entry.text);
        }
        this.scrollToBottom(stickToBottom);
    }

    renderAgentText(bubble, text) {
        if ('' === text) {
            return;
        }

        bubble.querySelector('[data-role="text"]').replaceChildren(DOMPurify.sanitize(marked.parse(text), { RETURN_DOM_FRAGMENT: true }));
    }

    showTyping(label) {
        const stickToBottom = this.isNearBottom();
        this.typingTarget.querySelector('[data-role="typing-label"]').textContent = label;
        this.typingTarget.classList.remove('hidden');
        this.animateTyping(true);
        this.armTypingTimeout();
        this.scrollToBottom(stickToBottom);
    }

    hideTyping() {
        clearTimeout(this.typingTimer);
        this.typingTarget.classList.add('hidden');
        this.animateTyping(false);
    }

    animateTyping(active) {
        this.typingTarget.querySelector('[data-controller="chat-loader"]').dataset.chatLoaderActiveValue = String(active);
    }

    armTypingTimeout() {
        clearTimeout(this.typingTimer);
        this.typingTimer = setTimeout(() => this.hideTyping(), TYPING_TIMEOUT_MS);
    }

    clearConversation() {
        this.listTarget.replaceChildren();
    }

    append(bubble) {
        this.listTarget.append(bubble);
        while (this.listTarget.children.length > MAX_BUBBLES) {
            this.listTarget.firstElementChild.remove();
        }
    }

    findBubble(id) {
        return this.listTarget.querySelector(`[data-entry-id="${CSS.escape(id)}"]`);
    }

    agentBubbles() {
        return this.listTarget.querySelectorAll('[data-author="alan"], [data-author="ada"]');
    }

    isNearBottom() {
        const scroller = this.scrollerTarget;

        return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < NEAR_BOTTOM_PX;
    }

    scrollToBottom(force) {
        if (force) {
            this.scrollerTarget.scrollTop = this.scrollerTarget.scrollHeight;
        }
    }

    setConnected(connected) {
        this.connected = connected;
        this.renderStatus();
    }

    renderStatus() {
        const key = this.connected ? this.conversationStatus : 'reconnecting';
        this.statusTarget.textContent = this.statusLabelsValue[key] ?? this.statusLabelsValue.running;
    }

    updateCounter() {
        this.counterTarget.textContent = `${this.inputTarget.value.length}/${this.maxLengthValue}`;
    }

    submitOnEnter(event) {
        if (event.isComposing || 'Enter' !== event.key || event.shiftKey) {
            return;
        }

        event.preventDefault();
        this.send();
    }

    async send() {
        const message = this.inputTarget.value.trim();
        if ('' === message || this.sendTarget.disabled) {
            return;
        }

        this.sendTarget.disabled = true;
        const response = await this.post(this.messageUrlValue, { message });
        if (202 === response?.status) {
            window.umami?.track('chat-message-sent', { length: message.length });
            this.inputTarget.value = '';
            this.updateCounter();
            this.clearFeedback();
            this.sendTarget.disabled = false;
            return;
        }

        await this.reportFailure(response, this.sendTarget);
    }

    async reset() {
        if (this.resetTarget.disabled || !window.confirm('Vider la conversation pour tout le monde ?')) {
            return;
        }

        this.resetTarget.disabled = true;
        const response = await this.post(this.resetUrlValue, {});
        if (202 === response?.status) {
            window.umami?.track('conversation-reset');
            this.showFeedback('Réinitialisation demandée…');
            this.resetTarget.disabled = false;
            return;
        }

        await this.reportFailure(response, this.resetTarget);
    }

    async post(url, body) {
        try {
            return await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                body: JSON.stringify(body),
            });
        } catch {
            return null;
        }
    }

    async reportFailure(response, button) {
        const payload = response ? await response.json().catch(() => ({})) : {};

        if (429 === response?.status) {
            const seconds = Number(response.headers.get('Retry-After')) || DEFAULT_RETRY_SECONDS;
            this.showFeedback(payload.error ?? `Réessaie dans ${this.formatDelay(seconds)}.`);
            setTimeout(() => {
                button.disabled = false;
            }, seconds * 1000);
            return;
        }

        button.disabled = false;
        if (422 === response?.status) {
            this.showFeedback(payload.violations?.[0]?.title ?? 'Message invalide.');
            return;
        }

        this.showFeedback(payload.error ?? 'Service momentanément indisponible.');
    }

    formatDelay(seconds) {
        return seconds >= 60 ? `${Math.ceil(seconds / 60)} min` : `${seconds} s`;
    }

    showFeedback(text) {
        this.feedbackTarget.textContent = text;
        this.feedbackTarget.classList.remove('hidden');
    }

    clearFeedback() {
        this.feedbackTarget.textContent = '';
        this.feedbackTarget.classList.add('hidden');
    }
}
