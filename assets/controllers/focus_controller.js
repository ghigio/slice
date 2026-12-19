import { Controller } from '@hotwired/stimulus';

/* Mette il cursore sul campo appena compare, es. la nota dopo «Scegli» dal menu. */
export default class extends Controller {
    connect() {
        this.element.focus();
    }
}
