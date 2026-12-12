import assert from 'node:assert/strict';
import { test } from 'node:test';
import { splitQuotedText } from '../../resources/js/lib/mail-quotes.ts';

void test('a Gmail attribution starts the quoted text', () => {
    const body =
        'Thanks, that works.\n\nOn Wed, Dec 9, 2026 at 3:23 AM <desk@example.test> wrote:\n\nEarlier note.';
    assert.deepEqual(splitQuotedText(body), {
        visible: 'Thanks, that works.',
        quoted: 'On Wed, Dec 9, 2026 at 3:23 AM <desk@example.test> wrote:\n\nEarlier note.',
    });
});

void test('an attribution wrapped over two lines is found', () => {
    const { visible, quoted } = splitQuotedText(
        'Sounds good.\nOn Sat, Nov 28, 2026, 9:26 PM Mira Noor\n<mira@example.test> wrote:\n> First note',
    );
    assert.equal(visible, 'Sounds good.');
    assert.ok(quoted?.startsWith('On Sat'));
});

void test('WebMail replies and Outlook separators fold too', () => {
    assert.equal(
        splitQuotedText('Yes, please.\n\nPartner Desk wrote:\n\nHello').visible,
        'Yes, please.',
    );
    assert.equal(
        splitQuotedText('See below.\n-----Original Message-----\nFrom: x')
            .visible,
        'See below.',
    );
});

void test('a trailing block of > lines is quoted, inline replies are not', () => {
    assert.equal(
        splitQuotedText('Agreed.\n\n> earlier\n> text\n').visible,
        'Agreed.',
    );
    assert.equal(
        splitQuotedText('> question one\nanswer one\n> question two').quoted,
        null,
    );
});

void test('a body that is only a quote stays visible', () => {
    const body = 'On Mon, Dec 7, 2026 Mira wrote:\n> Hello';
    assert.deepEqual(splitQuotedText(body), { visible: body, quoted: null });
    assert.deepEqual(splitQuotedText('No quote here.'), {
        visible: 'No quote here.',
        quoted: null,
    });
});
