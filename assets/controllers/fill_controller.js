import { Controller } from '@hotwired/stimulus';

/* Pulsanti rapidi: copiano il proprio valore nel campo «field» (es. le persone del gruppo nella pagina della pizza). */
export default class extends Controller {
    static targets = ['field'];

    fill(event) {
        this.fieldTarget.value = event.params.value;
        this.fieldTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }
}
