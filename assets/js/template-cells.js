/**
 * Table cells of templates without the paragraph the visual editor puts in them.
 *
 * ProseMirror needs a block in every cell, so the editor's HTML has <td><p>…</p></td>. Mail
 * clients (and the mail preview) give that paragraph its margins: a blank line above and below
 * the content of every cell. A cell that holds just one paragraph is therefore saved without
 * it, its alignment moved to the cell; loaded again, the editor adds the paragraph back.
 * Cells with several paragraphs, other paragraph attributes or a nested table stay as they are.
 */
const CELL_WITH_ONE_PARAGRAPH = /<(td|th)\b([^>]*)><p(?:\s+style="([^"]*)")?>((?:(?!<\/?(?:p|td|th|table)\b)[\s\S])*)<\/p><\/\1>/gi;

export function unwrapCellParagraphs(html) {
    if (!html) {
        return '';
    }

    return html.replace(CELL_WITH_ONE_PARAGRAPH, (match, tag, attributes, style, content) =>
        `<${tag}${withStyle(attributes, style)}>${content}</${tag}>`);
}

/** The cell's attributes with the paragraph's style added to its own; the paragraph's wins. */
function withStyle(attributes, style) {
    if (!style || !style.trim()) {
        return attributes;
    }

    const existing = attributes.match(/\sstyle="([^"]*)"/i);
    if (!existing) {
        return `${attributes} style="${style.trim()}"`;
    }
    const own = existing[1].trim();
    const merged = own ? `${own.replace(/;?$/, ';')} ${style.trim()}` : style.trim();

    return attributes.replace(existing[0], ` style="${merged}"`);
}
