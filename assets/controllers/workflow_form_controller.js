import { Controller } from '@hotwired/stimulus';
import { request as httpRequest, send } from '../js/http.js';
import { enableDeletePopover } from '../js/utils.js';

/**
 * Manages the dynamic workflow create/edit form.
 *
 * When the trigger type changes, fetches compatible conditions and actions
 * from the server and repopulates the dropdowns. Supports multiple conditions
 * (AND logic) via repeatable condition rows.
 */
export default class extends Controller {
    static targets = [
        'triggerType', 'triggerConfig', 'triggerConfigJson',
        'conditionsContainer', 'conditionsJson',
        'actionType', 'actionConfig', 'actionConfigJson',
        'previewCard', 'previewResults', 'previewHead', 'previewBody',
        'logContainer',
    ];
    static values = {
        compatibleUrl: String,
        previewUrl: String,
        logUrl: String,
        translations: Object,
    };

    connect() {
        this._conditionCounter = 0;

        // Load execution log if the container is present. Only after the options: the log
        // brings CSRF tokens that the session keeps, and a request running at the same time
        // could write its older session over them where the session storage does not lock.
        const loadLogs = () => {
            if (this.hasLogContainerTarget && this.logUrlValue) {
                this._loadLogs(this.logUrlValue);
            }
        };

        // If editing an existing workflow, load compatible options for current trigger
        const currentTrigger = this.triggerTypeTarget.value;
        if (currentTrigger) {
            this._loadCompatibleOptions(currentTrigger, true, loadLogs);
            this._updatePreviewVisibility();
        } else {
            loadLogs();
        }

        if (this.hasLogContainerTarget && this.logUrlValue) {
            this.logContainerTarget.addEventListener('click', (event) => {
                const link = event.target.closest('a[data-page]');
                if (!link) return;
                event.preventDefault();
                const page = Number.parseInt(link.dataset.page, 10);
                if (!Number.isInteger(page) || page < 1) return;
                const separator = this.logUrlValue.includes('?') ? '&' : '?';
                const query = new URLSearchParams({ page: String(page) });
                this._loadLogs(`${this.logUrlValue}${separator}${query}`);
            });
        }
    }

    onTriggerChange() {
        const triggerType = this.triggerTypeTarget.value;
        this.triggerConfigTarget.innerHTML = '';
        this.conditionsContainerTarget.innerHTML = '';
        this._clearSection(this.actionTypeTarget, this.actionConfigTarget);
        this._hidePreview();
        this._updatePreviewVisibility();

        if (triggerType) {
            this._loadCompatibleOptions(triggerType, false);
        }
    }

    // --- Condition management ---

    addCondition() {
        if (!this._currentConditions || this._currentConditions.length === 0) return;
        this._addConditionRow();
    }

    removeCondition(event) {
        const row = event.currentTarget.closest('[data-condition-row]');
        if (row) row.remove();
    }

    onConditionTypeChange(event) {
        const row = event.currentTarget.closest('[data-condition-row]');
        const configContainer = row.querySelector('[data-condition-config]');
        configContainer.innerHTML = '';
        const conditionType = event.currentTarget.value;
        if (conditionType && this._currentConditions) {
            const cond = this._currentConditions.find(c => c.type === conditionType);
            if (cond && cond.configSchema && cond.configSchema.length > 0) {
                this._renderConfigFields(configContainer, cond.configSchema, `condition-${row.dataset.conditionIndex}`);
            }
        }
    }

    runPreview() {
        const triggerType = this.triggerTypeTarget.value;
        if (!triggerType) return;

        this.collectConfigJson();

        const data = {
            triggerType: triggerType,
            triggerConfig: this.triggerConfigJsonTarget.value || '{}',
            conditions: this.conditionsJsonTarget.value || '[]',
        };

        this.previewResultsTarget.classList.remove('d-none');
        this.previewBodyTarget.innerHTML = `<tr><td colspan="10" class="text-center py-3 text-body-secondary"><i class="fas fa-spinner fa-spin me-1"></i>${this.translationsValue.preview_loading || 'Loading...'}</td></tr>`;

        httpRequest({
            url: this.previewUrlValue,
            method: 'POST',
            data: data,
            onSuccess: (text) => {
                const result = JSON.parse(text);
                this._renderPreview(result);
            },
            onError: (msg) => {
                this.previewBodyTarget.innerHTML = `<tr><td colspan="10" class="text-center py-3 text-danger">${msg}</td></tr>`;
            },
        });
    }

    // Called before form submit to collect config JSON (also used as Stimulus action)
    collectConfigJson() {
        this.triggerConfigJsonTarget.value = this._gatherConfig(this.triggerConfigTarget);
        this.actionConfigJsonTarget.value = this._gatherConfig(this.actionConfigTarget);
        this.conditionsJsonTarget.value = this._gatherConditions();
    }

    _gatherConfig(container) {
        return JSON.stringify(this._gatherConfigObject(container));
    }

    /** Serializes all [data-config-key] controls of a container into a plain object. */
    _gatherConfigObject(container) {
        const config = {};
        container.querySelectorAll('[data-config-key]').forEach(input => {
            const key = input.dataset.configKey;
            // List fields are wrapper elements without a value; their rows carry the data.
            if (input.dataset.configList !== undefined) {
                config[key] = Array.from(input.querySelectorAll('[data-attachment-row] select'))
                    .map(select => select.selectedOptions[0]?.dataset.attachmentItem)
                    .filter(Boolean)
                    .map(json => JSON.parse(json));
                return;
            }
            config[key] = input.type === 'number' ? Number(input.value) : input.value;
        });
        return config;
    }

    _gatherConditions() {
        const rows = this.conditionsContainerTarget.querySelectorAll('[data-condition-row]');
        const conditions = [];
        rows.forEach(row => {
            const select = row.querySelector('[data-condition-type-select]');
            if (!select || !select.value) return;
            const configContainer = row.querySelector('[data-condition-config]');
            const config = configContainer ? this._gatherConfigObject(configContainer) : {};
            conditions.push({ type: select.value, config });
        });
        return JSON.stringify(conditions);
    }

    _loadCompatibleOptions(triggerType, isRestore, onDone = null) {
        httpRequest({
            url: this.compatibleUrlValue,
            method: 'POST',
            data: { triggerType },
            onSuccess: (text) => {
                const result = JSON.parse(text);
                this._currentConditions = result.conditions;
                this._populateActions(result.actions, isRestore);

                if (result.triggerConfigSchema && result.triggerConfigSchema.length > 0) {
                    this._renderConfigFields(this.triggerConfigTarget, result.triggerConfigSchema, 'trigger');
                    if (isRestore) {
                        this._restoreConfig(this.triggerConfigTarget, this.triggerConfigJsonTarget.value);
                    }
                }

                // Restore conditions if editing
                if (isRestore) {
                    this._restoreConditions();
                }
            },
            onComplete: onDone,
        });
    }

    _restoreConditions() {
        const savedConditions = (() => {
            try { return JSON.parse(this.conditionsJsonTarget.value); }
            catch { return []; }
        })();

        if (!Array.isArray(savedConditions) || savedConditions.length === 0) return;

        savedConditions.forEach(saved => {
            const row = this._addConditionRow(saved.type);
            if (row && saved.config) {
                const configContainer = row.querySelector('[data-condition-config]');
                if (configContainer) {
                    this._restoreConfig(configContainer, JSON.stringify(saved.config));
                }
            }
        });
    }

    _addConditionRow(preselectedType) {
        if (!this._currentConditions) return null;

        const index = this._conditionCounter++;
        // One condition is a row of the form grid (label left, select and remove button right),
        // followed by its own fields; several conditions are set apart by a line (settings.css).
        const row = document.createElement('div');
        row.dataset.conditionRow = '';
        row.dataset.conditionIndex = index;
        row.className = 'workflow-condition';

        const removeLabel = this.translationsValue.remove_condition || 'Remove';
        const typeLabel = this.translationsValue.condition_type || '';
        const selectId = `wf-condition-${index}-type`;

        // Build condition type select
        const options = this._currentConditions
            .filter(c => c.type) // skip the empty "no condition" entry
            .map(c => `<option value="${c.type}"${c.type === preselectedType ? ' selected' : ''}>${c.label}</option>`)
            .join('');

        row.innerHTML = `
            <div class="row mb-3">
                <label for="${selectId}" class="col-sm-4 col-form-label text-sm-end">${typeLabel}</label>
                <div class="col-sm d-flex align-items-center gap-2">
                    <select class="form-select" id="${selectId}" data-condition-type-select
                            data-action="change->workflow-form#onConditionTypeChange">
                        <option value="">--</option>
                        ${options}
                    </select>
                    <button type="button" class="btn btn-icon text-danger flex-shrink-0"
                            title="${removeLabel}" aria-label="${removeLabel}"
                            data-action="click->workflow-form#removeCondition">
                        <i class="fas fa-trash-alt" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <div data-condition-config></div>
        `;

        this.conditionsContainerTarget.appendChild(row);

        // If preselected, render config fields
        if (preselectedType) {
            const cond = this._currentConditions.find(c => c.type === preselectedType);
            if (cond && cond.configSchema && cond.configSchema.length > 0) {
                const configContainer = row.querySelector('[data-condition-config]');
                this._renderConfigFields(configContainer, cond.configSchema, `condition-${index}`);
            }
        }

        return row;
    }

    onActionChange() {
        this.actionConfigTarget.innerHTML = '';
        const actionType = this.actionTypeTarget.value;
        if (actionType && this._currentActions) {
            const action = this._currentActions.find(a => a.type === actionType);
            if (action && action.configSchema && action.configSchema.length > 0) {
                this._renderConfigFields(this.actionConfigTarget, action.configSchema, 'action');
            }
        }
    }

    _populateActions(actions, isRestore) {
        const select = this.actionTypeTarget;
        const savedValue = this.actionTypeTarget.dataset.restoreValue || '';
        this._currentActions = actions;

        select.innerHTML = `<option value="">-- --</option>`;
        (actions || []).forEach(a => {
            const opt = document.createElement('option');
            opt.value = a.type;
            opt.textContent = a.label;
            if (isRestore && a.type === savedValue) opt.selected = true;
            select.appendChild(opt);
        });

        // Restore action config if editing
        if (isRestore && savedValue) {
            const action = actions.find(a => a.type === savedValue);
            if (action && action.configSchema && action.configSchema.length > 0) {
                this._renderConfigFields(this.actionConfigTarget, action.configSchema, 'action');
                this._restoreConfig(this.actionConfigTarget, this.actionConfigJsonTarget.value);
            }
        }
    }

    _renderConfigFields(container, schema, prefix) {
        container.innerHTML = '';
        schema.forEach(field => {
            // Each field is a row of the form grid: label left from sm, the field and its help right
            const div = document.createElement('div');
            div.className = 'row mb-3';
            const id = `wf-${prefix}-${field.key}`;
            const label = field.label || field.key;
            const help = field.help ? `<div class="form-text">${field.help}</div>` : '';
            const row = (control) => `
                <label for="${id}" class="col-sm-4 col-form-label text-sm-end">${label}</label>
                <div class="col-sm">${control}${help}</div>`;

            // Store showIf metadata on the wrapper div for later evaluation
            if (field.showIf) {
                div.dataset.showIfKey = field.showIf.key;
                div.dataset.showIfValue = field.showIf.value;
                div.classList.add('d-none'); // hidden by default; evaluated after render
            }

            // Visible only while the referenced list field holds at least one entry.
            // With showIfAnyItemTypes only entries of those item types count, so a field
            // that belongs to one kind of attachment stays hidden for the others.
            if (field.showIfAny) {
                div.dataset.showIfAnyKey = field.showIfAny;
                if (Array.isArray(field.showIfAnyItemTypes) && field.showIfAnyItemTypes.length > 0) {
                    div.dataset.showIfAnyItemTypes = field.showIfAnyItemTypes.join(',');
                }
                div.classList.add('d-none');
            }

            if (field.type === 'attachment_list') {
                // A list of rows, not one field: the label names it without pointing at an input
                div.innerHTML = `
                    <div class="col-sm-4 col-form-label text-sm-end">${label}</div>
                    <div class="col-sm" data-field-body>
                        ${field.help ? `<div class="form-text mt-0 mb-2">${field.help}</div>` : ''}
                    </div>`;
                div.querySelector('[data-field-body]').appendChild(this._buildAttachmentList(field, id));
                container.appendChild(div);
                return;
            }

            if (field.type === 'number') {
                div.innerHTML = row(`
                    <input type="number" class="form-control" id="${id}"
                           data-config-key="${field.key}"
                           value="${field.default ?? ''}"
                           ${field.min !== undefined ? `min="${field.min}"` : ''}
                           ${field.max !== undefined ? `max="${field.max}"` : ''}>`);
            } else if (field.type === 'select' && field.options) {
                let options = field.options.map(o =>
                    `<option value="${o.value}"${o.value === (field.default ?? '') ? ' selected' : ''}>${o.label}</option>`
                ).join('');
                div.innerHTML = row(`<select class="form-select" id="${id}" data-config-key="${field.key}">${options}</select>`);
            } else if (field.type === 'email') {
                div.innerHTML = row(`
                    <input type="email" class="form-control" id="${id}"
                           data-config-key="${field.key}"
                           value="${field.default ?? ''}">`);
            } else {
                div.innerHTML = row(`
                    <input type="text" class="form-control" id="${id}"
                           data-config-key="${field.key}"
                           value="${field.default ?? ''}">`);
            }
            container.appendChild(div);
        });

        // Evaluate initial showIf visibility and bind change listeners
        this._updateShowIf(container);
        container.addEventListener('change', () => this._updateShowIf(container));
    }

    /**
     * Builds the repeatable attachment rows. The wrapper carries data-config-key so
     * _gatherConfigObject finds it; the option groups are kept on the element itself
     * because rows are added lazily (via the add button or when restoring a config).
     */
    _buildAttachmentList(field, id) {
        const box = document.createElement('div');
        box.dataset.configKey = field.key;
        box.dataset.configList = '';
        box._attachmentGroups = field.groups || [];
        box._attachmentLabels = {
            select: field.selectLabel || '--',
            stale: field.staleLabel || '--',
            remove: field.removeLabel || '',
        };

        if (box._attachmentGroups.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'text-body-secondary small';
            empty.textContent = field.emptyText || '';
            box.appendChild(empty);
            return box;
        }

        const rows = document.createElement('div');
        rows.dataset.attachmentRows = '';
        box.appendChild(rows);

        const add = document.createElement('button');
        add.type = 'button';
        add.className = 'btn btn-sm btn-secondary';
        add.id = `${id}-add`;
        add.innerHTML = '<i class="fas fa-plus me-1"></i>';
        add.append(field.addLabel || '+');
        add.addEventListener('click', () => this._addAttachmentRow(box, null));
        box.appendChild(add);

        return box;
    }

    /** Adds one attachment row; `preselectedKey` restores a stored item. */
    _addAttachmentRow(box, preselectedKey) {
        const rows = box.querySelector('[data-attachment-rows]');
        if (!rows) return null;

        const labels = box._attachmentLabels || {};
        const row = document.createElement('div');
        row.dataset.attachmentRow = '';
        // Same layout as the condition rows so both lists look alike.
        row.className = 'd-flex align-items-center gap-2 mb-2';

        // Built via DOM APIs on purpose: template names are user-authored and
        // data-attachment-item carries JSON with quotes.
        const select = document.createElement('select');
        select.className = 'form-select';
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = labels.select || '--';
        select.appendChild(placeholder);

        let matched = false;
        (box._attachmentGroups || []).forEach(group => {
            const optgroup = document.createElement('optgroup');
            optgroup.label = group.label;
            (group.items || []).forEach(item => {
                const option = document.createElement('option');
                option.value = item.key;
                option.textContent = item.label;
                option.dataset.attachmentItem = JSON.stringify(item.item);
                if (item.key === preselectedKey) {
                    option.selected = true;
                    matched = true;
                }
                optgroup.appendChild(option);
            });
            select.appendChild(optgroup);
        });

        // The stored document no longer exists (template deleted or hidden). Keep the
        // row visible so the loss is obvious; it has no item and drops out on save.
        if (preselectedKey && !matched) {
            const stale = document.createElement('option');
            stale.value = '';
            stale.disabled = true;
            stale.selected = true;
            stale.textContent = labels.stale || '--';
            select.insertBefore(stale, select.firstChild);
        }

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-icon text-danger flex-shrink-0';
        remove.title = labels.remove || '';
        remove.setAttribute('aria-label', labels.remove || '');
        remove.innerHTML = '<i class="fas fa-trash-alt" aria-hidden="true"></i>';
        remove.addEventListener('click', () => {
            row.remove();
            // Removal fires no change event of its own, but fields depending on this
            // list (showIfAny) have to be re-evaluated.
            box.dispatchEvent(new Event('change', { bubbles: true }));
        });

        row.append(select, remove);
        rows.appendChild(row);

        return row;
    }

    /** Maps a stored attachment item back to the option key emitted by the server. */
    _attachmentKey(item) {
        if (!item || typeof item !== 'object') return '';
        return item.type === 'pdf_template' ? `pdf_template:${item.templateId}` : (item.type || '');
    }

    /** Show/hide fields with data-show-if-* based on current sibling select values. */
    _updateShowIf(container) {
        const conditionalFields = container.querySelectorAll('[data-show-if-key]');
        conditionalFields.forEach(div => {
            const key = div.dataset.showIfKey;
            const expectedValue = div.dataset.showIfValue;
            // A list wrapper has no value and can never be a showIf source.
            const control = container.querySelector(`[data-config-key="${key}"]:not([data-config-list])`);
            const currentValue = control ? control.value : '';
            div.classList.toggle('d-none', currentValue !== expectedValue);
        });

        container.querySelectorAll('[data-show-if-any-key]').forEach(div => {
            const list = container.querySelector(`[data-config-key="${div.dataset.showIfAnyKey}"][data-config-list]`);
            const itemTypes = div.dataset.showIfAnyItemTypes
                ? div.dataset.showIfAnyItemTypes.split(',')
                : null;
            div.classList.toggle('d-none', !this._hasListEntries(list, itemTypes));
        });
    }

    /** True when the list holds at least one row with an actual selection. */
    /** @param {string[]|null} itemTypes only count rows holding one of these item types */
    _hasListEntries(list, itemTypes = null) {
        if (!list) return false;
        return Array.from(list.querySelectorAll('[data-attachment-row] select')).some(select => {
            const item = select.selectedOptions[0]?.dataset.attachmentItem;
            if (!item) return false;
            if (!itemTypes) return true;
            try {
                return itemTypes.includes(JSON.parse(item).type);
            } catch {
                return false;
            }
        });
    }

    _restoreConfig(container, jsonStr) {
        if (!jsonStr) return;
        try {
            const config = JSON.parse(jsonStr);
            Object.entries(config).forEach(([key, value]) => {
                const input = container.querySelector(`[data-config-key="${key}"]`);
                if (!input) return;
                if (input.dataset.configList !== undefined) {
                    input.querySelectorAll('[data-attachment-row]').forEach(row => row.remove());
                    (Array.isArray(value) ? value : []).forEach(
                        item => this._addAttachmentRow(input, this._attachmentKey(item))
                    );
                    return;
                }
                input.value = value;
            });
            // Re-evaluate showIf after values are restored
            this._updateShowIf(container);
        } catch (e) { /* ignore */ }
    }

    _clearSection(select, configContainer) {
        select.innerHTML = '<option value="">--</option>';
        configContainer.innerHTML = '';
    }

    _hidePreview() {
        this.previewResultsTarget.classList.add('d-none');
        this.previewBodyTarget.innerHTML = '';
        this.previewHeadTarget.innerHTML = '';
    }

    _updatePreviewVisibility() {
        const selectedOption = this.triggerTypeTarget.selectedOptions[0];
        const isEventDriven = selectedOption && selectedOption.dataset.eventDriven === '1';
        this.previewCardTarget.classList.toggle('d-none', isEventDriven);
    }

    _loadLogs(url) {
        // `url` is the server-rendered workflow log route (plus a validated
        // numeric page), never a URL derived from document.location. The
        // returned fragment is Twig-rendered with autoescaping enabled.
        send(url)
            .then(r => r.text())
            .then(html => {
                this.logContainerTarget.innerHTML = html;
                // Scheduled runs can be discarded; the log then shows the note about it
                enableDeletePopover({
                    root: this.logContainerTarget,
                    onSuccess: () => this._loadLogs(this.logUrlValue),
                });
            })
            .catch(() => { this.logContainerTarget.innerHTML = ''; });
    }

    _renderPreview(result) {
        const entities = result.entities || [];
        if (entities.length === 0) {
            this.previewBodyTarget.innerHTML = `<tr><td colspan="10" class="text-center py-3 text-body-secondary">${this.translationsValue.preview_empty || 'No entities found'}</td></tr>`;
            this.previewHeadTarget.innerHTML = '';
            return;
        }

        // Build columns from first entity's keys
        const columns = Object.keys(entities[0]);
        this.previewHeadTarget.innerHTML = '<tr>' + columns.map(c => `<th class="small">${c}</th>`).join('') + '</tr>';

        this.previewBodyTarget.innerHTML = entities.map(entity =>
            '<tr>' + columns.map(col => `<td class="small">${entity[col] ?? ''}</td>`).join('') + '</tr>'
        ).join('');

        // Show count (singular vs plural)
        const countTpl = entities.length === 1
            ? (this.translationsValue.preview_count_one || '%count% record found')
            : (this.translationsValue.preview_count || '%count% records found');
        const countText = countTpl.replace('%count%', entities.length);
        const countRow = `<tr><td colspan="${columns.length}" class="text-body-secondary small text-end py-1">${countText}</td></tr>`;
        this.previewBodyTarget.innerHTML += countRow;
    }
}
