/**
 * Money labels for the report and dashboard charts (resources/js/charts.js).
 *
 * The symbol comes from the server (App\Support\Currency) and goes in front of the
 * amount, as "$", "£" or a code. The minus goes in front of the symbol, as
 * App\Support\Money prints it: "-$2K", never "$-2K".
 */

function withSymbol(symbol, n, text) {
    // An amount that rounds to nothing is "$0", not "-$0".
    return (n < 0 && /[1-9]/.test(text) ? '-' : '') + symbol + text;
}

/** One decimal, or none for a whole number of thousands or millions. */
function short(n) {
    return Number.isInteger(n) ? n.toFixed(0) : n.toFixed(1);
}

/** Full precision for tooltips, abbreviated for axis ticks. */
export function makeFormatter(symbol, decimals) {
    const sym = symbol || '';
    const dp = Number.isInteger(decimals) ? decimals : 2;

    return {
        full: (v) => {
            const n = Number(v);
            if (!Number.isFinite(n)) {
                return '';
            }
            return withSymbol(sym, n, Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: dp, maximumFractionDigits: dp }));
        },
        axis: (v) => {
            const n = Number(v);
            if (!Number.isFinite(n)) {
                return '';
            }
            const a = Math.abs(n);
            if (a >= 1_000_000) {
                return withSymbol(sym, n, short(a / 1_000_000) + 'M');
            }
            if (a >= 1_000) {
                return withSymbol(sym, n, short(a / 1_000) + 'K');
            }
            return withSymbol(sym, n, a.toFixed(0));
        },
    };
}
