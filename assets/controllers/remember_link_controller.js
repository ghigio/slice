import { Controller } from '@hotwired/stimulus';
import { remember } from '../recent_links.js';

/* Ricorda su questo dispositivo la pagina del gruppo o della serata, per ritrovarla dalla home. */
export default class extends Controller {
    static values = { kind: String, name: String, evening: String, date: String, path: String };

    connect() {
        remember({ kind: this.kindValue, path: this.pathValue, name: this.nameValue, evening: this.eveningValue, date: this.dateValue });
    }
}
