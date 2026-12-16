import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { applyThemeToDom, normalizeTheme, persistTheme, readSavedTheme } from '@fleetbase/console/utils/console-theme';

export default class LayoutHeaderThemeModeToggleComponent extends Component {
    @service theme;
    @service currentUser;
    @tracked currentTheme = readSavedTheme();

    constructor() {
        super(...arguments);
        if (this.theme && typeof this.theme.on === 'function') {
            this.theme.on('theme.changed', this.onThemeChanged);
        }
    }

    willDestroy() {
        super.willDestroy(...arguments);
        if (this.theme && typeof this.theme.off === 'function') {
            this.theme.off('theme.changed', this.onThemeChanged);
        }
    }

    get isDark() {
        return this.currentTheme === 'dark';
    }

    @action onThemeChanged(nextTheme) {
        if (nextTheme === 'light' || nextTheme === 'dark') {
            this.currentTheme = nextTheme;
            applyThemeToDom(nextTheme);
            persistTheme(nextTheme);
        }
    }

    @action toggleTheme(event) {
        event?.preventDefault?.();
        event?.stopPropagation?.();

        const nextTheme = normalizeTheme(this.isDark ? 'light' : 'dark');
        this.currentTheme = nextTheme;

        // 1. Immediately update <html>, <body>, and localStorage('fl-console-theme')
        applyThemeToDom(nextTheme);
        persistTheme(nextTheme);

        // 2. Sync Fleetbase's ThemeService & user-options storage safely
        try {
            if (this.theme && typeof this.theme.setTheme === 'function') {
                this.theme.setTheme(nextTheme);
            }
        } catch {
            // Ensure ThemeService's tracked state and user option still stay aligned
            try {
                if (this.theme) {
                    this.theme.currentTheme = nextTheme;
                }
            } catch {
                // Ignore service state error
            }
            try {
                if (this.currentUser && typeof this.currentUser.setOption === 'function') {
                    this.currentUser.setOption('theme', nextTheme);
                }
            } catch {
                // Ignore storage error
            }
        }

        // 3. Re-assert both <html> and <body> after ThemeService so neither element
        // can remain stuck on data-theme="dark" or .dark / .dark-theme
        applyThemeToDom(nextTheme);
    }
}
