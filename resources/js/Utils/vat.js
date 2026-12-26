// The VAT rates used in Egypt. Any other rate is saved as typed; the
// screen only points it out, in case 41 was meant to be 14.
const USUAL_VAT_RATES = [0, 14];

export function isUnusualVat(rate) {
    return !USUAL_VAT_RATES.includes(Number(rate) || 0);
}
