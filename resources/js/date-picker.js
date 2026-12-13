/**
 * Clicking a date field opens its calendar. Every date field in the app is a
 * native <input type="date"> (<flux:input type="date">), whose calendar Chrome
 * and Edge open only from the small icon at the field's edge — a click
 * anywhere else just lands the cursor on the month, day or year. This opens
 * the browser's own calendar from a click anywhere in the field; Firefox and
 * Safari already do that, and showPicker() leaves an open calendar alone.
 *
 *  - Click only, not focus: tabbing into a date field doesn't pop a calendar,
 *    so typing a date stays the fast path (Alt+↓ or Space still opens it).
 *  - One listener on document, so it covers every date field — in modals,
 *    swapped in by Livewire, or arriving via wire:navigate — without any
 *    markup on the fields themselves.
 *  - Read-only and disabled fields are left alone; showPicker() throws on
 *    them anyway.
 *
 * It also bounds the year. With no max, Chrome's year segment takes up to six
 * digits (the spec allows dates up to 275760), so typing 20231115 leaves the
 * field empty and typing a US-order 11152023 makes it 111520-02-03, which the
 * server then refuses as "not a valid date". A four-digit max makes the year
 * segment move on after four digits, so a date types the way it reads; a min of
 * 1900 makes the browser flag a year typed in the wrong order (1115-02-23)
 * before the form is sent. Fields that set their own min or max keep them.
 */

const PICKER_TYPES = new Set(['date', 'month', 'week', 'datetime-local']);

/**
 * Should a click on this input open the browser's calendar?
 *
 * @param {{
 *   type?: string|null,
 *   readOnly?: boolean,
 *   disabled?: boolean,
 *   supported?: boolean,
 * }} field
 * @returns {boolean}
 */
export function opensCalendar({ type, readOnly = false, disabled = false, supported = false }) {
    return supported
        && PICKER_TYPES.has(String(type ?? '').toLowerCase())
        && !readOnly
        && !disabled;
}

/** The year range every date field gets unless it sets its own. */
const YEAR_BOUNDS = {
    date: { min: '1900-01-01', max: '9999-12-31' },
    month: { min: '1900-01', max: '9999-12' },
    week: { min: '1900-W01', max: '9999-W52' },
    'datetime-local': { min: '1900-01-01T00:00', max: '9999-12-31T23:59' },
};

/**
 * The min and max to give a field that has none: null for an input that isn't
 * a date field, and only the bounds the field doesn't already set.
 *
 * @param {{ type?: string|null, min?: string|null, max?: string|null }} field
 * @returns {{ min?: string, max?: string }|null}
 */
export function yearBoundsFor({ type, min = '', max = '' }) {
    const bounds = YEAR_BOUNDS[String(type ?? '').toLowerCase()];
    if (!bounds) {
        return null;
    }

    const missing = {};
    if (!min) {
        missing.min = bounds.min;
    }
    if (!max) {
        missing.max = bounds.max;
    }

    return missing;
}

/**
 * Give a date field its year bounds. Run on focus, before the first keystroke;
 * a Livewire morph drops attributes the server didn't render, so the next
 * focus puts them back.
 *
 * @param {HTMLInputElement} el
 */
function boundYear(el) {
    const missing = yearBoundsFor({ type: el.type, min: el.getAttribute('min'), max: el.getAttribute('max') });
    if (!missing) {
        return;
    }

    for (const [name, value] of Object.entries(missing)) {
        el.setAttribute(name, value);
    }
}

export function installDatePicker() {
    if (window._datePickerBound) {
        return;
    }

    window._datePickerBound = true;

    document.addEventListener('focusin', (event) => {
        if (event.target instanceof HTMLInputElement) {
            boundYear(event.target);
        }
    });

    document.addEventListener('click', (event) => {
        const el = event.target;
        if (!(el instanceof HTMLInputElement)) {
            return;
        }

        boundYear(el);

        const open = opensCalendar({
            type: el.type,
            readOnly: el.readOnly,
            disabled: el.disabled,
            supported: typeof el.showPicker === 'function',
        });

        if (!open) {
            return;
        }

        try {
            el.showPicker();
        } catch (e) {
            /* no user activation, or inside a cross-origin frame — the icon still works */
        }
    });
}
