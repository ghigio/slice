import { Controller } from '@hotwired/stimulus';
import { forget, list } from '../recent_links.js';

/*
 * Home: elenco dei link ricordati su questo dispositivo. I dati si inseriscono solo come testo.
 * Ogni link si verifica con una richiesta HEAD: se la serata o il gruppo non esistono più (404) si dimentica.
 */
export default class extends Controller {
    static targets = ['list', 'row'];

    connect() {
        this.render();
        this.check();
    }

    render() {
        const entries = list();
        this.listTarget.replaceChildren(...entries.map((entry) => this.row(entry)));
        this.element.hidden = entries.length === 0;
    }

    row(entry) {
        const row = this.rowTarget.content.firstElementChild.cloneNode(true);
        const link = row.querySelector('[data-recent-link]');
        link.href = entry.path;
        row.querySelector('[data-recent-link-name]').textContent = entry.name;
        const date = new Date(entry.date + 'T00:00:00').toLocaleDateString('it-IT', { day: '2-digit', month: '2-digit', year: 'numeric' });
        row.querySelector('[data-recent-link-detail]').textContent = `${entry.kind === 'gruppo' ? entry.evening : 'Gestione della serata'} · ${date}`;
        const remove = row.querySelector('[data-recent-link-remove]');
        remove.setAttribute('aria-label', `Togli ${entry.name} da questo dispositivo`);
        remove.addEventListener('click', () => {
            forget(entry.path);
            this.render();
        });

        return row;
    }

    async check() {
        for (const entry of list()) {
            try {
                const response = await fetch(entry.path, { method: 'HEAD', credentials: 'same-origin', cache: 'no-store' });
                if (response.status === 404) {
                    forget(entry.path);
                    this.render();
                }
            } catch {
                // Rete assente: il link resta.
            }
        }
    }
}
