import { Controller } from '@hotwired/stimulus';

const FRAMES = ['⣾', '⣽', '⣻', '⢿', '⡿', '⣟', '⣯', '⣷'];

export default class extends Controller {
    static targets = ['spinner'];
    static values = {
        interval: { type: Number, default: 80 },
        active: { type: Boolean, default: true },
    };

    initialize() {
        this.frameIndex = 0;
        this.timer = null;
    }

    connect() {
        if (this.activeValue) {
            this.start();
        }
    }

    disconnect() {
        this.stop();
    }

    activeValueChanged(active) {
        if (active) {
            this.start();
        } else {
            this.stop();
        }
    }

    start() {
        if (null !== this.timer) {
            return;
        }

        this.timer = window.setInterval(() => this.tick(), this.intervalValue);
    }

    stop() {
        window.clearInterval(this.timer);
        this.timer = null;
    }

    tick() {
        this.frameIndex = (this.frameIndex + 1) % FRAMES.length;
        this.spinnerTarget.textContent = FRAMES[this.frameIndex];
    }
}
