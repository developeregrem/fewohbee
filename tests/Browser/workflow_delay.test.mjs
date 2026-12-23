// A delayed automation: its form shows the delay it was saved with, and a run that waits for it
// can be discarded from the log of the automation, which then notes it. The automation (switched
// off, so that no other test's booking is held back by it) and its waiting run are set up in the
// database under fixed ids and taken away again.
import assert from 'node:assert/strict';
import { after, before } from 'node:test';
import { baseUrl, confirmDeletePopover, controllersLoaded, signedInPage, uiTest } from './support/app.mjs';
import { runSql } from './support/database.mjs';

const workflowId = 990001;
const runId = 990001;
const row = `tr[data-pending-run="${runId}"]`;

function removeWorkflow() {
    runSql(`DELETE FROM workflow_logs WHERE workflow_id = ${workflowId}`);
    runSql(`DELETE FROM workflow_pending_runs WHERE workflow_id = ${workflowId}`);
    runSql(`DELETE FROM workflows WHERE id = ${workflowId}`);
}

let browserPage;
before(async () => {
    removeWorkflow();
    runSql(`INSERT INTO workflows (id, name, is_enabled, is_system, trigger_type, trigger_config, conditions, action_type, action_config, priority, created_at, updated_at)
        VALUES (${workflowId}, 'Browser test delay', 0, 0, 'reservation.created', '{"delayMinutes":"120"}', '[]',
            'create_in_app_notification', '{"severity":"info"}', 0, NOW(), NOW())`);
    runSql(`INSERT INTO workflow_pending_runs (id, workflow_id, entity_class, entity_id, context, due_at, created_at)
        SELECT ${runId}, ${workflowId}, 'App\\\\Entity\\\\Reservation', MIN(id), '[]', NOW() + INTERVAL 100 MINUTE, NOW() FROM reservations`);
    browserPage = await signedInPage({ width: 1440, height: 900 });
});
after(async () => {
    removeWorkflow();
    await browserPage?.close();
});
const page = () => browserPage;

uiTest('a waiting run of a delayed automation is shown with its delay and can be discarded', page, async (page) => {
    await page.goto(`${baseUrl}/settings/workflows/${workflowId}/edit`);
    await controllersLoaded(page, 'workflow-form');

    await page.waitFor('#wf-trigger-delayMinutes', { message: 'the trigger offers no delay' });
    await page.waitFor(() => document.getElementById('wf-trigger-delayMinutes').value === '120',
        { message: 'the saved delay is not selected' });

    await page.waitFor(row, { message: 'the log does not show the waiting run' });
    await page.click(`#workflow-pending-cancel-${runId}`);
    await confirmDeletePopover(page);

    await page.waitFor(`() => !document.querySelector('${row}')
        && document.querySelector('[data-workflow-form-target="logContainer"] tbody tr .bg-warning-subtle') !== null`,
    { message: 'the log was not reloaded with the discarded run' });
    assert.equal(await page.count('[data-workflow-form-target="logContainer"] tbody tr'), 1);
});
