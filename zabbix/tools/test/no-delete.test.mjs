/**
 * The owner's rule, held by a test: ElasticPro never deletes a host, a user or a user group in
 * Zabbix. Where Cluster Management used to delete them it now disables and keeps them (2.1.22:
 * hosts tagged elasticpro:removed, the DL account disabled through its user group).
 *
 * Fails when any PHP or JavaScript a module ships — every module folder and shared/, not their
 * test/ folders, not tools/ — calls API::Host()->delete, API::User()->delete or
 * API::UserGroup()->delete, or names host.delete, user.delete or usergroup.delete (a JSON-RPC
 * call, or a frontend script building one). tools/ is not scanned: the live test harnesses and
 * the mock (tools/mock) delete the fixtures they made themselves on a test Zabbix, and are never
 * shipped. Revoking an API token (embed-module/lib/Pairing.php, API::Token()->delete) is wanted
 * and is neither a host nor a user, so it does not match.
 *
 * The fake Zabbix the PHP suites run against (clients-module/test/fake-zabbix.php) has no
 * host.delete, user.delete or usergroup.delete either: a module calling one fails there too.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { ZABBIX, moduleDirs } from '../version.mjs';

/** What counts as deleting a host, a user or a user group. Case-insensitive, spaces allowed. */
export const FORBIDDEN = [
  /API::(Host|User|UserGroup)\s*\(\s*\)\s*->\s*delete\s*\(/i,
  /\b(host|user|usergroup)\.delete\b/i,
];

/** The lines of a source that break the rule: [{line, text}]. */
export function offences(source) {
  const out = [];
  source.split('\n').forEach((text, i) => {
    if (FORBIDDEN.some((re) => re.test(text))) out.push({ line: i + 1, text: text.trim() });
  });
  return out;
}

/** Every shipped .php and .js file: under each module folder and shared/, outside test/ and node_modules/. */
export function shippedSources(root = ZABBIX) {
  const out = [];
  const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      if (e.isDirectory()) {
        if (e.name === 'test' || e.name === 'node_modules' || e.name.startsWith('.')) continue;
        walk(path.join(dir, e.name));
      }
      else if (/\.(php|js|mjs)$/.test(e.name)) out.push(path.join(dir, e.name));
    }
  };
  for (const dir of [...moduleDirs(), 'shared']) {
    if (fs.existsSync(path.join(root, dir))) walk(path.join(root, dir));
  }
  return out;
}

test('no shipped module code deletes a host, a user or a user group', () => {
  const files = shippedSources();
  assert.ok(files.length > 50, `found only ${files.length} module sources: the scan is not looking where the modules are`);
  assert.ok(files.some((f) => f.endsWith(path.join('clients-module', 'lib', 'Reconciler.php'))), 'Reconciler.php is not scanned');
  assert.ok(files.some((f) => f.endsWith(path.join('clients-module', 'lib', 'AlertRouting.php'))), 'AlertRouting.php is not scanned');
  const found = [];
  for (const f of files) {
    for (const o of offences(fs.readFileSync(f, 'utf8'))) found.push(`${path.relative(ZABBIX, f)}:${o.line}: ${o.text}`);
  }
  assert.deepEqual(found, [], `ElasticPro must never delete a host, a user or a user group in Zabbix — disable and keep it instead:\n${found.join('\n')}`);
});

test('the matcher catches the calls 2.1.21 made, in either spelling', () => {
  // The three lines this release removed, as they were (Reconciler.php, AlertRouting.php).
  for (const line of [
    "$this->api(API::Host()->delete(array_values(array_column($hosts, 'hostid'))), _('delete hosts'));",
    "if ($user) { self::api(API::User()->delete([$user['userid']]), _('remove the DL account')); }",
    "if ($group) { self::api(API::UserGroup()->delete([$group['usrgrpid']]), _('remove the DL user group')); }",
    "api('host.delete', [h['hostid'] for h in hosts])",
    "{\"jsonrpc\":\"2.0\",\"method\":\"user.delete\",\"params\":[\"7\"]}",
    "request('usergroup.delete', ids)",
    'API::host() -> delete ($ids);',
  ]) assert.equal(offences(line).length, 1, `not caught: ${line}`);
});

test('and lets through what is not a host or a user', () => {
  for (const line of [
    'return API::Token()->delete([$tokenid]) !== false;',
    "self::api(API::Action()->update(['actionid' => $id, 'status' => ACTION_STATUS_DISABLED]), _('turn off'));",
    "$this->api(API::UserMacro()->delete($ids), _('remove the ElasticPro macros'));",
    "$this->api(API::Maintenance()->delete($ids), _('end the maintenance'));",
    "self::api(API::Report()->delete([$report['reportid']]), _('remove the weekly report'));",
    "if (picked.has(r.id)) picked.delete(r.id);",
    '// the host is disabled and kept, never deleted',
  ]) assert.deepEqual(offences(line), [], `wrongly caught: ${line}`);
});
