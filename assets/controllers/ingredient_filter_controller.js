import { Controller } from '@hotwired/stimulus';

/*
 * Ricerca degli ingredienti del menu: mentre si digita mostra solo i suggerimenti che contengono il testo
 * (senza distinzione di maiuscole e accenti). Frecce per spostarsi, Invio per scegliere, Esc per chiudere.
 * La scelta è un'azione del live component, che aggiunge il «fagiolino» e svuota il campo.
 */
export default class extends Controller {
    static targets = ['input', 'list', 'option', 'empty'];

    connect() {
        this.active = -1;
    }

    open() {
        this.filter();
    }

    filter() {
        const query = normalize(this.inputTarget.value);
        let visible = 0;
        this.optionTargets.forEach((option) => {
            const match = option.dataset.search.includes(query);
            option.classList.toggle('d-none', !match);
            option.classList.remove('active');
            visible += match ? 1 : 0;
        });
        this.active = -1;
        this.emptyTarget.classList.toggle('d-none', visible > 0);
        this.show(true);
    }

    navigate(event) {
        const visible = this.optionTargets.filter((o) => !o.classList.contains('d-none'));
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            this.show(true);
            if (visible.length === 0) return;
            this.active = (this.active + (event.key === 'ArrowDown' ? 1 : -1) + visible.length) % visible.length;
            visible.forEach((o, i) => o.classList.toggle('active', i === this.active));
            visible[this.active].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter') {
            // Non deve inviare il form della pizza.
            event.preventDefault();
            const chosen = visible[this.active] ?? (visible.length === 1 ? visible[0] : null);
            chosen?.click();
        } else if (event.key === 'Escape') {
            this.show(false);
        }
    }

    // Il click su un suggerimento arriva dopo il blur del campo: non chiudere l'elenco prima.
    keep(event) {
        event.preventDefault();
    }

    closeLater() {
        setTimeout(() => this.show(false), 150);
    }

    show(visible) {
        this.listTarget.classList.toggle('d-none', !visible);
        this.inputTarget.setAttribute('aria-expanded', visible ? 'true' : 'false');
    }
}

function normalize(value) {
    return value.normalize('NFD').replace(/\p{Mn}/gu, '').toLowerCase().replace(/\s+/g, ' ').trim();
}
