import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/*
 * Ricerca nel menu: mentre si digita mostra le pizze e gli ingredienti che contengono il testo
 * (senza distinzione di maiuscole e accenti); le pizze solo con testo digitato. Frecce per spostarsi,
 * Invio per scegliere, Esc per chiudere. Una pizza è un link alla sua pagina; un ingrediente è un'azione
 * del live component, che aggiunge il «fagiolino» e svuota il campo.
 */
export default class extends Controller {
    static targets = ['input', 'list', 'option', 'pizzaOption', 'pizzaHeading', 'ingredientHeading', 'empty'];

    async connect() {
        this.active = -1;
        // Il re-render del live component conserva le classi messe qui: dopo ogni render si ricalcola l'elenco.
        const component = await getComponent(this.element.closest('[data-controller~="live"]'));
        component.on('render:finished', () => {
            const open = !this.listTarget.classList.contains('d-none') && document.activeElement === this.inputTarget;
            this.refresh();
            this.show(open);
        });
    }

    open() {
        this.filter();
    }

    filter() {
        this.refresh();
        this.show(true);
    }

    refresh() {
        const query = normalize(this.inputTarget.value);
        const pizzas = this.toggle(this.pizzaOptionTargets, (search) => query !== '' && search.includes(query));
        const ingredients = this.toggle(this.optionTargets, (search) => search.includes(query));
        this.pizzaHeadingTargets.forEach((h) => h.classList.toggle('d-none', pizzas === 0));
        this.ingredientHeadingTargets.forEach((h) => h.classList.toggle('d-none', ingredients === 0));
        this.active = -1;
        this.emptyTarget.classList.toggle('d-none', pizzas + ingredients > 0);
    }

    toggle(options, matches) {
        let visible = 0;
        options.forEach((option) => {
            const match = matches(option.dataset.search);
            option.classList.toggle('d-none', !match);
            option.classList.remove('active');
            visible += match ? 1 : 0;
        });
        return visible;
    }

    // Voci visibili nell'ordine della pagina: prima le pizze, poi gli ingredienti.
    visibleOptions() {
        return [...this.pizzaOptionTargets, ...this.optionTargets].filter((o) => !o.classList.contains('d-none'));
    }

    navigate(event) {
        const visible = this.visibleOptions();
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            this.show(true);
            if (visible.length === 0) return;
            this.active = (this.active + (event.key === 'ArrowDown' ? 1 : -1) + visible.length) % visible.length;
            visible.forEach((o, i) => o.classList.toggle('active', i === this.active));
            visible[this.active].scrollIntoView({ block: 'nearest' });
        } else if (event.key === 'Enter') {
            // Non deve inviare il form della pizza; su una pizza il click segue il link.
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
