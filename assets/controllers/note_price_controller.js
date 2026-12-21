import { Controller } from '@hotwired/stimulus';

/*
 * Pizza con nota: il prezzo lo conferma l'organizzatore. Quando la nota è nuova (diversa da quella iniziale
 * e non vuota) il gruppo vede l'avviso e il pulsante senza prezzo; per l'organizzatore il campo prezzo si
 * svuota, salvo che il prezzo l'abbia scritto lui. Togliendo la nota tutto torna com'era.
 */
export default class extends Controller {
    static targets = ['note', 'price', 'hint', 'submit'];
    static values = { initialNote: String };

    connect() {
        this.initialPrice = this.hasPriceTarget ? this.priceTarget.value : '';
        this.priceTyped = false;
        this.update();
    }

    typed() {
        this.priceTyped = true;
    }

    update() {
        const note = this.noteTarget.value.trim();
        const unpriced = note !== '' && note !== this.initialNoteValue.trim();
        this.hintTargets.forEach((hint) => hint.classList.toggle('d-none', !unpriced));
        this.submitTargets.forEach((submit) => {
            submit.textContent = unpriced ? submit.dataset.notePricePlainLabel : submit.dataset.notePricePricedLabel;
        });
        if (this.hasPriceTarget && !this.priceTyped) {
            this.priceTarget.value = unpriced ? '' : this.initialPrice;
        }
    }
}
