/**
 * The link button of the Tiptap editors (templates in the visual mode, conversations, texts of the
 * online booking): asks for the address, filled in with the link at the cursor or in the selection
 * so that it can be changed. An empty address takes the link away, cancel leaves everything as it
 * was. Without a selection and outside a link, the address goes in as linked text of its own.
 *
 * @param {import('@tiptap/core').Editor} editor
 * @param {string} [prompt] the question asked, translated by the page
 */
export function editLink(editor, prompt = 'URL') {
    const current = editor.getAttributes('link').href ?? '';
    const answer = window.prompt(prompt, current);
    if (answer === null) {
        return;
    }
    const href = answer.trim();
    // The whole link at the cursor, not just the letters selected
    const chain = editor.chain().focus().extendMarkRange('link');
    if (href === '') {
        chain.unsetLink().run();
    } else if (editor.state.selection.empty && !editor.isActive('link')) {
        chain.insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] }).run();
    } else {
        chain.setLink({ href }).run();
    }
}
