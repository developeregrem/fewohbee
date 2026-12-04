// States the interface cannot bring about in a test, set directly in the test database the test
// server works on (bin/run-tests.sh, APP_ENV=test): a conflict comes from the import of another
// portal's calendar.
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const projectRoot = fileURLToPath(new URL('../../../', import.meta.url));

/** Runs a statement on the test database; numbers only go into it */
export function runSql(statement) {
    execFileSync(process.env.PHP_BIN || 'php', ['bin/console', 'dbal:run-sql', statement], {
        cwd: projectRoot,
        env: { ...process.env, APP_ENV: 'test' },
        stdio: 'pipe',
    });
}

/**
 * Makes reservations conflicts, as an import marks a stay it could not place; with `clashWith`
 * the first one moves onto that reservation's room and days, as an import of a stay that overlaps
 * it. A conflict is not in the plan, but in the list of conflicts.
 */
export function markConflicts(ids, { clashWith = null } = {}) {
    const list = ids.map(Number).join(', ');
    runSql(`UPDATE reservations SET is_conflict = 1, is_conflict_ignored = 0 WHERE id IN (${list})`);
    if (clashWith !== null) {
        runSql(`UPDATE reservations r JOIN reservations o ON o.id = ${Number(clashWith)}
            SET r.appartment_id = o.appartment_id, r.start_date = o.start_date, r.end_date = o.end_date
            WHERE r.id = ${Number(ids[0])}`);
    }
}

/** Ordinary reservations again, so they show in the plan and can be deleted there */
export function clearConflicts(ids) {
    runSql(`UPDATE reservations SET is_conflict = 0, is_conflict_ignored = 0 WHERE id IN (${ids.map(Number).join(', ')})`);
}
