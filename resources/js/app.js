import './bootstrap';

import Alpine from 'alpinejs';

window.Alpine = Alpine;

Alpine.data('passwordStrengthField', (labels = {}) => ({
    password: '',
    confirmation: '',
    showPassword: false,
    showConfirm: false,
    touched: false,
    submitBlocked: false,
    copied: false,
    labels,

    init() {
        const form = this.$el.closest('form');
        if (form) {
            form.addEventListener('submit', (event) => {
                if (!this.allMet) {
                    event.preventDefault();
                    this.touched = true;
                    this.submitBlocked = true;
                    this.$refs.passwordInput?.focus();
                }
            });
        }
    },

    get hasMinLength() {
        return this.password.length >= 8;
    },

    get hasMixedCase() {
        return /[A-Z]/.test(this.password) && /[a-z]/.test(this.password);
    },

    get hasNumber() {
        return /[0-9]/.test(this.password);
    },

    get hasSymbol() {
        return /[^A-Za-z0-9\s]/.test(this.password);
    },

    get passedCount() {
        return [
            this.hasMinLength,
            this.hasMixedCase,
            this.hasNumber,
            this.hasSymbol,
        ].filter(Boolean).length;
    },

    get allMet() {
        return this.passedCount === 4;
    },

    get passwordsMatch() {
        return this.confirmation.length > 0 && this.password === this.confirmation;
    },

    get passwordsMismatch() {
        return this.confirmation.length > 0 && this.password !== this.confirmation;
    },

    get showWarning() {
        return (this.submitBlocked || (this.touched && this.password.length > 0)) && !this.allMet;
    },

    get strengthLevel() {
        if (this.password.length === 0) {
            return 'empty';
        }
        if (this.allMet) {
            return 'strong';
        }
        if (this.passedCount === 3) {
            return 'good';
        }
        if (this.passedCount === 2) {
            return 'fair';
        }

        return 'weak';
    },

    get strengthLabel() {
        switch (this.strengthLevel) {
            case 'strong':
                return this.labels.strong || 'Strong';
            case 'good':
                return this.labels.good || 'Good';
            case 'fair':
                return this.labels.fair || 'Fair';
            case 'weak':
                return this.labels.weak || 'Weak';
            default:
                return this.labels.empty || 'Not set';
        }
    },

    onPasswordInput() {
        this.copied = false;
        if (this.allMet) {
            this.submitBlocked = false;
        }
    },

    onPasswordBlur() {
        if (this.password.length > 0) {
            this.touched = true;
        }
    },

    generateStrongPassword() {
        const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        const lower = 'abcdefghijkmnopqrstuvwxyz';
        const digits = '23456789';
        const symbols = '!@#$%^&*-_=+?';
        const pool = upper + lower + digits + symbols;

        const pick = (chars) => {
            const array = new Uint32Array(1);
            window.crypto.getRandomValues(array);
            return chars[array[0] % chars.length];
        };

        const chars = [
            pick(upper),
            pick(upper),
            pick(lower),
            pick(lower),
            pick(digits),
            pick(digits),
            pick(symbols),
            pick(symbols),
        ];

        while (chars.length < 14) {
            chars.push(pick(pool));
        }

        for (let i = chars.length - 1; i > 0; i--) {
            const array = new Uint32Array(1);
            window.crypto.getRandomValues(array);
            const j = array[0] % (i + 1);
            [chars[i], chars[j]] = [chars[j], chars[i]];
        }

        const generated = chars.join('');
        this.password = generated;
        this.confirmation = generated;
        this.showPassword = true;
        this.showConfirm = true;
        this.touched = true;
        this.submitBlocked = false;
        this.copied = false;
    },

    async copyGeneratedPassword() {
        if (!this.password || !navigator.clipboard) {
            return;
        }
        try {
            await navigator.clipboard.writeText(this.password);
            this.copied = true;
            setTimeout(() => {
                this.copied = false;
            }, 2000);
        } catch {
            // Clipboard permission optional
        }
    },
}));

Alpine.start();
