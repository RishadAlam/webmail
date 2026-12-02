import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initials } from '../../resources/js/lib/mail.ts';

void test('initials skip separators and symbols between words', () => {
    assert.equal(initials('SEO | Debutify'), 'SD');
    assert.equal(initials('Noor Rahman'), 'NR');
    assert.equal(initials('  mira  '), 'M');
    assert.equal(initials('Александра Петрова'), 'АП');
    assert.equal(initials('— · —'), '?');
});
