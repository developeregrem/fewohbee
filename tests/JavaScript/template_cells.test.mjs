// Table cells of templates as the visual editor saves them (assets/js/template-cells.js)
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { unwrapCellParagraphs } = await import('../../assets/js/template-cells.js');

test('a cell with one paragraph is saved without it', () => {
    assert.equal(
        unwrapCellParagraphs('<table><tbody><tr><th><p>Leistung</p></th><td><p>[[ position.description ]]</p></td><td><p></p></td></tr></tbody></table>'),
        '<table><tbody><tr><th>Leistung</th><td>[[ position.description ]]</td><td></td></tr></tbody></table>',
    );
});

test('the alignment of the paragraph moves to the cell', () => {
    assert.equal(unwrapCellParagraphs('<td><p style="text-align: right;">12,50 €</p></td>'), '<td style="text-align: right;">12,50 €</td>');
    assert.equal(
        unwrapCellParagraphs('<td colspan="4" style="width: 20%"><p style="text-align: center;">x</p></td>'),
        '<td colspan="4" style="width: 20%; text-align: center;">x</td>',
    );
    assert.equal(unwrapCellParagraphs('<td style="text-align: right;"><p>[[ sumMisc ]] €</p></td>'), '<td style="text-align: right;">[[ sumMisc ]] €</td>');
});

test('formatting inside the paragraph is kept', () => {
    assert.equal(
        unwrapCellParagraphs('<td><p><strong>Summe</strong><br>[[ sumMisc ]] €</p></td>'),
        '<td><strong>Summe</strong><br>[[ sumMisc ]] €</td>',
    );
});

test('cells with several paragraphs, other paragraph attributes or a nested table stay', () => {
    const cases = [
        '<td><p>one</p><p>two</p></td>',
        '<td><p class="lead">x</p></td>',
        '<td><p data-if="invoice.remark">x</p></td>',
        '<td><table><tbody><tr><td><p>inner</p></td></tr></tbody></table></td>',
    ];
    assert.equal(unwrapCellParagraphs(cases[0]), cases[0]);
    assert.equal(unwrapCellParagraphs(cases[1]), cases[1]);
    assert.equal(unwrapCellParagraphs(cases[2]), cases[2]);
    assert.equal(unwrapCellParagraphs(cases[3]), '<td><table><tbody><tr><td>inner</td></tr></tbody></table></td>',
        'the inner cell is unwrapped, the outer one holds a table');
});

test('paragraphs outside of tables and other tags starting alike are left alone', () => {
    assert.equal(unwrapCellParagraphs('<p>Hallo</p><table><thead><tr><th><p>A</p></th></tr></thead></table>'), '<p>Hallo</p><table><thead><tr><th>A</th></tr></thead></table>');
    assert.equal(unwrapCellParagraphs('<td><pre>x</pre></td>'), '<td><pre>x</pre></td>');
    assert.equal(unwrapCellParagraphs(''), '');
    assert.equal(unwrapCellParagraphs(null), '');
});
