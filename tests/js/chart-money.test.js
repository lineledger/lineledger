import { test } from 'node:test';
import assert from 'node:assert/strict';

import { makeFormatter } from '../../resources/js/chart-money.js';

test('axis ticks put the minus in front of the symbol', () => {
    const { axis } = makeFormatter('$', 2);

    assert.equal(axis(-2000), '-$2K');
    assert.equal(axis(-2500), '-$2.5K');
    assert.equal(axis(-1_500_000), '-$1.5M');
    assert.equal(axis(-500), '-$500');
});

test('axis ticks leave amounts of zero or more without a sign', () => {
    const { axis } = makeFormatter('$', 2);

    assert.equal(axis(0), '$0');
    assert.equal(axis(-0), '$0');
    assert.equal(axis(-0.4), '$0');
    assert.equal(axis(500), '$500');
    assert.equal(axis(2000), '$2K');
    assert.equal(axis(3_000_000), '$3M');
});

test('tooltips put the minus in front of the symbol, to the cent', () => {
    const { full } = makeFormatter('$', 2);
    const amount = (1234.5).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    assert.equal(full(-1234.5), `-$${amount}`);
    assert.equal(full(1234.5), `$${amount}`);
    assert.ok(!full(-0.001).startsWith('-'));
});

test('other currencies follow the same rule', () => {
    assert.equal(makeFormatter('£', 2).axis(-2000), '-£2K');
    assert.equal(makeFormatter('CA$', 2).axis(-2000), '-CA$2K');
    assert.equal(makeFormatter('¥', 0).full(-500), '-¥500');
    assert.equal(makeFormatter('', 2).axis(-2000), '-2K');
});

test('a value that is not a number has no label', () => {
    assert.equal(makeFormatter('$', 2).axis('x'), '');
    assert.equal(makeFormatter('$', 2).full(undefined), '');
});
