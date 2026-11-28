if (!document.documentElement.dataset.aatQuickStartDisclosure) {
    document.documentElement.dataset.aatQuickStartDisclosure = 'true';
    document.addEventListener('click', (event) => {
        const toggle = event.target.closest?.('[data-aat-quick-start-disclosure]');
        if (toggle) {
            const instructions = document.getElementById(toggle.getAttribute('aria-controls'));
            const show = instructions.classList.toggle('is-open');
            instructions.inert = !show;
            toggle.setAttribute('aria-expanded', String(show));
            toggle.querySelector('[data-aat-quick-start-label]').textContent = show
                ? toggle.dataset.hideLabel
                : toggle.dataset.showLabel;
        }
    });
}

if (!document.documentElement.dataset.aatSettings) {
    document.documentElement.dataset.aatSettings = 'true';
    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('[data-aat-default-prompt]');
        const prompt = button?.closest('form')?.querySelector('textarea[name="settings[prompt]"]');

        if (prompt) {
            prompt.value = button.dataset.aatDefaultPrompt;
            prompt.dispatchEvent(new Event('input', { bubbles: true }));
            prompt.focus();
        }
    });
}
