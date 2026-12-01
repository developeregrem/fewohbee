import { Controller } from '@hotwired/stimulus';
import { enableDeletePopover } from '../js/utils.js';

/**
 * Stimulus controller for managing room category images in the admin modal.
 * Handles file upload, deletion (via delete_popover pattern),
 * primary image toggle, and drag & drop reorder.
 *
 * Targets:
 *   - grid: Container div for the image tiles
 *   - fileInput: Hidden file input for selecting images
 *   - tileTemplate: <template> with an empty tile (_images_tab.html.twig); an uploaded image is a
 *     copy of it, so it looks like the tiles rendered by the server
 *
 * Values:
 *   - uploadUrl: POST endpoint for uploading images (built via Twig path())
 *   - reorderUrl: POST endpoint for persisting image order (built via Twig path())
 *
 * Per-card data attributes (set in Twig via path()):
 *   - data-primary-url: POST endpoint for setting this image as primary
 *   - data-popover="delete" + data-bs-content: delete popover (via delete_popover.html.twig)
 */
export default class extends Controller {
    static targets = ['grid', 'fileInput', 'tileTemplate'];
    static values = {
        uploadUrl: String,
        reorderUrl: String,
        labelDelete: String,
        labelCancel: String,
    };

    /** Initializes delete popovers with a callback that removes the card from the grid */
    connect() {
        this._initDeletePopovers();
    }

    /** Opens the native file picker when the upload button is clicked */
    selectFiles() {
        this.fileInputTarget.click();
    }

    /** Handles file selection: uploads each file and appends the resulting thumbnail card */
    async handleFileSelect(event) {
        const files = event.target.files;
        if (!files.length) return;

        const formData = new FormData();
        for (const file of files) {
            formData.append('files[]', file);
        }

        try {
            const response = await fetch(this.uploadUrlValue, {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (!response.ok) {
                const err = await response.json().catch(() => ({}));
                alert(err.error || 'Upload fehlgeschlagen');
                return;
            }

            const images = await response.json();
            images.forEach(img => this.appendImageCard(img));
            this._initDeletePopovers();
            this.updateEmptyState();
        } catch (e) {
            alert('Upload fehlgeschlagen: ' + e.message);
        }

        // Reset file input so the same file can be re-selected
        event.target.value = '';
    }

    /** Sets an image as the primary (hero) image using the URL from data-primary-url */
    async setPrimary(event) {
        const card = event.target.closest('[data-image-id]');
        const url = card.dataset.primaryUrl;

        const response = await fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (response.ok) {
            // One main image: its tile is marked (is-primary), its star pressed
            this.gridTarget.querySelectorAll('[data-image-id]').forEach(tile => this._markPrimary(tile, tile === card));
        }
    }

    // === Drag & Drop reorder ===

    /** Marks the dragged card and stores its reference */
    dragStart(event) {
        this.draggedCard = event.target.closest('[data-image-id]');
        this.draggedCard.classList.add('opacity-50');
        event.dataTransfer.effectAllowed = 'move';
    }

    /** Allows drop by preventing the default browser behavior */
    dragOver(event) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
    }

    /** Inserts the dragged card before the drop target and persists the new order */
    async drop(event) {
        event.preventDefault();
        const target = event.target.closest('[data-image-id]');
        if (!target || target === this.draggedCard) return;

        // Insert before or after depending on position
        const rect = target.getBoundingClientRect();
        const midX = rect.left + rect.width / 2;
        if (event.clientX < midX) {
            this.gridTarget.insertBefore(this.draggedCard, target);
        } else {
            this.gridTarget.insertBefore(this.draggedCard, target.nextSibling);
        }

        this.draggedCard.classList.remove('opacity-50');
        await this.persistOrder();
    }

    /** Removes the drag visual indicator when dragging ends */
    dragEnd() {
        if (this.draggedCard) {
            this.draggedCard.classList.remove('opacity-50');
        }
    }

    /** Sends the current card order to the server using the reorder URL from Twig */
    async persistOrder() {
        const order = [...this.gridTarget.querySelectorAll('[data-image-id]')].map(
            el => parseInt(el.dataset.imageId)
        );

        await fetch(this.reorderUrlValue, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ order }),
        });
    }

    /**
     * Appends the tile of a newly uploaded image: a copy of the empty tile in the <template>, with
     * image, addresses and the delete confirmation filled in. The confirmation mirrors the
     * structure of delete_popover.html.twig.
     */
    appendImageCard(img) {
        const tile = this.tileTemplateTarget.content.firstElementChild.cloneNode(true);
        tile.dataset.imageId = img.id;
        tile.dataset.primaryUrl = img.primaryUrl;
        tile.querySelector('img').src = img.thumbnailUrl;
        this._markPrimary(tile, img.isPrimary);

        const popoverForm = document.createElement('form');
        popoverForm.setAttribute('action', img.deleteUrl);

        const popoverButtons = document.createElement('div');
        popoverButtons.className = 'text-center';

        const confirmDelete = document.createElement('a');
        confirmDelete.className = 'btn btn-danger btn-sm popover-delete';
        confirmDelete.textContent = this.labelDeleteValue;

        const cancelDelete = document.createElement('a');
        cancelDelete.className = 'btn btn-secondary btn-sm popover-cancel';
        cancelDelete.textContent = this.labelCancelValue;

        popoverButtons.append(confirmDelete, document.createTextNode(' '), cancelDelete);

        const csrfInput = document.createElement('input');
        csrfInput.type = 'hidden';
        csrfInput.name = '_token';
        csrfInput.setAttribute('value', img.csrfToken);
        popoverForm.append(popoverButtons, csrfInput);

        tile.querySelector('[data-popover="delete"]').dataset.bsContent = popoverForm.outerHTML;

        this.gridTarget.appendChild(tile);
    }

    _markPrimary(tile, isPrimary) {
        tile.classList.toggle('is-primary', isPrimary);
        tile.querySelector('.rc-img-primary')?.setAttribute('aria-pressed', isPrimary ? 'true' : 'false');
    }

    /** Shows or hides the "no images" message based on whether images exist */
    updateEmptyState() {
        const emptyMsg = this.element.querySelector('.rc-img-empty');
        if (emptyMsg) {
            emptyMsg.hidden = this.gridTarget.children.length > 0;
        }
    }

    /** Initializes delete popovers, removing the card on successful deletion */
    _initDeletePopovers() {
        enableDeletePopover({
            root: this.element,
            onSuccess: (triggerEl) => {
                const card = triggerEl.closest('[data-image-id]');
                if (card) card.remove();
                this.updateEmptyState();
            },
        });
    }
}
