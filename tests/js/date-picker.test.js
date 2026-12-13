import { test } from 'node:test';
import assert from 'node:assert/strict';

import { opensCalendar, yearBoundsFor } from '../../resources/js/date-picker.js';

const field = (overrides = {}) => ({ type: 'date', supported: true, ...overrides });

test('a click on a date field opens the calendar', () => {
    assert.equal(opensCalendar(field()), true);
});

test('the other calendar-backed input types open it too', () => {
    assert.equal(opensCalendar(field({ type: 'month' })), true);
    assert.equal(opensCalendar(field({ type: 'week' })), true);
    assert.equal(opensCalendar(field({ type: 'datetime-local' })), true);
});

test('the type is matched without regard to case', () => {
    assert.equal(opensCalendar(field({ type: 'DATE' })), true);
});

test('other inputs never open it', () => {
    assert.equal(opensCalendar(field({ type: 'text' })), false);
    assert.equal(opensCalendar(field({ type: 'number' })), false);
    assert.equal(opensCalendar(field({ type: 'search' })), false);
    assert.equal(opensCalendar(field({ type: 'time' })), false);
    assert.equal(opensCalendar(field({ type: '' })), false);
    assert.equal(opensCalendar(field({ type: undefined })), false);
    assert.equal(opensCalendar(field({ type: null })), false);
});

test('a read-only or disabled date field stays closed', () => {
    assert.equal(opensCalendar(field({ readOnly: true })), false);
    assert.equal(opensCalendar(field({ disabled: true })), false);
});

test('a browser without showPicker is left to its own behaviour', () => {
    assert.equal(opensCalendar(field({ supported: false })), false);
    assert.equal(opensCalendar({ type: 'date' }), false);
});

test('a date field with no bounds gets a four-digit year range', () => {
    assert.deepEqual(yearBoundsFor({ type: 'date' }), { min: '1900-01-01', max: '9999-12-31' });
    assert.deepEqual(yearBoundsFor({ type: 'date', min: null, max: null }), { min: '1900-01-01', max: '9999-12-31' });
});

test('the other calendar-backed types get bounds in their own format', () => {
    assert.deepEqual(yearBoundsFor({ type: 'month' }), { min: '1900-01', max: '9999-12' });
    assert.deepEqual(yearBoundsFor({ type: 'week' }), { min: '1900-W01', max: '9999-W52' });
    assert.deepEqual(yearBoundsFor({ type: 'datetime-local' }), { min: '1900-01-01T00:00', max: '9999-12-31T23:59' });
    assert.deepEqual(yearBoundsFor({ type: 'DATE' }), { min: '1900-01-01', max: '9999-12-31' });
});

test('a field keeps the bounds it sets itself', () => {
    assert.deepEqual(yearBoundsFor({ type: 'date', min: '2026-01-01' }), { max: '9999-12-31' });
    assert.deepEqual(yearBoundsFor({ type: 'date', max: '2026-12-31' }), { min: '1900-01-01' });
    assert.deepEqual(yearBoundsFor({ type: 'date', min: '2026-01-01', max: '2026-12-31' }), {});
});

test('inputs that are not date fields get no bounds', () => {
    assert.equal(yearBoundsFor({ type: 'text' }), null);
    assert.equal(yearBoundsFor({ type: 'number' }), null);
    assert.equal(yearBoundsFor({ type: 'time' }), null);
    assert.equal(yearBoundsFor({ type: undefined }), null);
});
