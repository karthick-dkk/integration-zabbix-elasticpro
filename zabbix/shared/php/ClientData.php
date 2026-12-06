<?php declare(strict_types = 0);

namespace EpShared;

use API;

require_once __DIR__.'/Removed.php';

/**
 * The clients and their servers, read one way for every report that lists them: Client resources,
 * and Top hosts, which ranks the same servers. Two readings would drift — a decommissioned client
 * dropped from one and not the other, a server's figures taken one way here and another there —
 * so both ask this.
 *
 * Shared: ../../sync-assets.mjs copies this into each module, under that module's namespace.
 */
class ClientData {

	/** The master host macro a client's contract end date is kept in, YYYY-MM-DD (Cluster Management writes it). */
	public const CONTRACT_MACRO = '{$EP.CONTRACT.END}';

	/**
	 * The client master hosts this user can see, and the clients they describe. Decommissioned
	 * clients are left out unless $keepDecommissioned asks for them (the Client overview can
	 * show them on request); disabled ones stay, with a badge. Empty $groupids: every master host.
	 *
	 * Each client carries its status (active, disabled, decommissioned) and whether its master
	 * host is in a Zabbix maintenance, beside the badge that sums the two up.
	 *
	 * @return array{0: array, 1: array, 2: ?string}  [masters by hostid, clients by hostid, error]
	 */
	public static function clients(array $cfg, array $groupids, bool $keepDecommissioned = false): array {
		$names = Roles::templateNamesFor('master');
		$templates = API::Template()->get(['output' => ['templateid'], 'filter' => ['host' => $names]]);
		if (!$templates) {
			return [[], [], _s('Template "%1$s" is not in Zabbix, or your Zabbix user may not read it. A Super admin writes it on ElasticPro → Cluster Management, or gives your user group read permission on its template group.', $names[0])];
		}
		// Every template the mapping answers to counts: a site that renamed it and has hosts on
		// both the old name and the new one sees all of its clients, not whichever sorted first.
		$options = ['output' => ['hostid', 'name', 'maintenance_status'], 'templateids' => array_column($templates, 'templateid'),
			'selectTags' => ['tag', 'value'], 'preservekeys' => true];
		if ($groupids) {
			$options['groupids'] = getSubGroups($groupids);
		}
		// A removed client's master host is kept, disabled and tagged (Removed): it is no client.
		$masters = Removed::inUse(API::Host()->get($options) ?: []);
		$macros = [];
		if ($masters) {
			foreach (API::UserMacro()->get(['output' => ['hostid', 'macro', 'value'], 'hostids' => array_keys($masters)]) ?: [] as $m) {
				$macros[$m['hostid']][$m['macro']] = (string) ($m['value'] ?? '');
			}
		}
		$clients = [];
		foreach ($masters as $hostid => $master) {
			$m = $macros[$hostid] ?? [];
			$status = in_array($m['{$EP.CLIENT.STATUS}'] ?? '', ['disabled', 'decommissioned'], true) ? $m['{$EP.CLIENT.STATUS}'] : 'active';
			// Decommissioned clients leave the report, unless the caller asked for them.
			if ($status === 'decommissioned' && !$keepDecommissioned) {
				unset($masters[$hostid]);
				continue;
			}
			$maintenance = (int) ($master['maintenance_status'] ?? 0) === 1;
			$clients[$hostid] = [
				'name' => ($m['{$GRP.CLIENT}'] ?? '') !== '' ? $m['{$GRP.CLIENT}'] : $master['name'],
				'type' => ($m['{$EP.CLIENT.TYPE}'] ?? '') !== '' ? $m['{$EP.CLIENT.TYPE}'] : Settings::defaultType($cfg),
				'badge' => $status === 'decommissioned' ? _('decommissioned') : ($status === 'disabled' ? _('disabled') : ($maintenance ? _('maintenance') : '')),
				'status' => $status,
				'maintenance' => $maintenance,
				'macros' => $m
			];
		}
		return [$masters, $clients, null];
	}

	/**
	 * A client's contract end date as Cluster Management stores it, or null when none is set or
	 * it is not a date like 2026-12-31.
	 */
	public static function contractEnd(array $macros): ?string {
		$v = trim((string) ($macros[self::CONTRACT_MACRO] ?? ''));
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			return null;
		}
		return $v;
	}

	/**
	 * Every client's machines, each with its role, IP, status and CPU, memory, disk and uptime.
	 * $figures false leaves the CPU, memory and disk figures unread (null) for a caller that
	 * reads its own items, so it does not ask Zabbix twice.
	 */
	public static function servers(array $roles, array $clients, bool $figures = true): array {
		if (!$clients) {
			return [];
		}
		$names = array_column($clients, 'name');
		$groups = array_column(API::HostGroup()->get(['output' => ['groupid', 'name'], 'filter' => ['name' => $names]]), 'groupid', 'name');
		if (!$groups) {
			return [];
		}
		$hosts = API::Host()->get(['output' => ['hostid', 'name'], 'groupids' => array_values($groups), 'selectHostGroups' => ['name'],
			'selectInterfaces' => ['ip', 'type', 'main', 'available'], 'selectTags' => ['tag', 'value'], 'preservekeys' => true]);
		// Each role's disks: / and its extra mounts, from the client's master host.
		$mounts = [];
		foreach ($clients as $c) {
			foreach (Roles::allRoles($roles) as $r) {
				$mounts[$c['name']][$r['id']] = Roles::diskMounts($c['macros'], $r['id']);
			}
		}
		$out = [];
		$want = [];
		foreach ($hosts as $hostid => $h) {
			// A server ElasticPro removed stays in its groups, disabled: it is not one of the client's.
			if (Removed::isRemoved($h)) {
				continue;
			}
			$gn = array_column($h['hostgroups'], 'name');
			$client = array_values(array_intersect($names, $gn))[0] ?? null;
			if ($client === null) {
				continue;
			}
			// The same reading of roles as the Clients page: every role whose group the host is in.
			$held = Roles::rolesOfGroups($roles, $gn);
			if (!$held) {
				continue;
			}
			$ids = array_column($held, 'id');
			$services = [];
			foreach ($h['tags'] ?? [] as $t) {
				if ($t['tag'] === 'ep-service' && !in_array($t['value'], $ids, true)) {
					$services[] = $t['value'];
				}
			}
			$ip = null;
			$avail = 0;
			foreach ($h['interfaces'] as $if) {
				if ($if['type'] == INTERFACE_TYPE_AGENT && $if['main'] == INTERFACE_PRIMARY) {
					$ip = $if['ip'];
					$avail = (int) $if['available'];
				}
			}
			$mine = [];
			foreach ($ids as $rid) {
				foreach ($mounts[$client][$rid] as $m) {
					if (!in_array($m, $mine, true)) {
						$mine[] = $m;
					}
				}
			}
			$out[$client][$hostid] = ['role' => implode(' + ', array_column($held, 'label')), 'roles' => $ids, 'services' => $services,
				'shared' => count($held) > 1 && !self::isSingleNode($held), 'single' => self::isSingleNode($held), 'host' => $h['name'], 'hostid' => $hostid, 'ip' => $ip ?? '',
				'status' => $avail === 1 ? 'up' : ($avail === 2 ? 'down' : 'unknown'), 'mount' => implode(', ', $mine),
				'disks' => array_map(fn($m) => ['mount' => $m, 'total' => null, 'used' => null], $mine),
				'cpu_cores' => null, 'cpu_used' => null, 'mem_total' => null, 'mem_used' => null, 'disk_total' => null, 'uptime' => null];
			$want[$hostid] = ['system.cpu.num' => 'cpu_cores', 'system.cpu.util' => 'cpu_used', 'vm.memory.size[total]' => 'mem_total',
				'vm.memory.utilization' => 'mem_used', 'system.uptime' => 'uptime'];
			foreach ($mine as $i => $m) {
				$want[$hostid]['vfs.fs.dependent.size['.$m.',total]'] = 'disk.'.$i.'.total';
				$want[$hostid]['vfs.fs.dependent.size['.$m.',pused]'] = 'disk.'.$i.'.used';
			}
		}
		if ($want && $figures) {
			$keys = array_unique(array_merge(...array_map('array_keys', array_values($want))));
			foreach (API::Item()->get(['output' => ['hostid', 'key_', 'lastvalue', 'lastclock', 'state'], 'hostids' => array_keys($want),
					'filter' => ['key_' => $keys]]) as $it) {
				$field = $want[$it['hostid']][$it['key_']] ?? null;
				if ($field === null || !self::known($it)) {
					continue;
				}
				foreach ($out as $client => $list) {
					if (!isset($list[$it['hostid']])) {
						continue;
					}
					if (preg_match('/^disk\.(\d+)\.(total|used)$/', $field, $m)) {
						$out[$client][$it['hostid']]['disks'][(int) $m[1]][$m[2]] = (float) $it['lastvalue'];
					}
					else {
						$out[$client][$it['hostid']][$field] = (float) $it['lastvalue'];
					}
				}
			}
		}
		// A server's disk size: the sum of the sizes known, only when measured. Each disk keeps its
		// own use; there is no one "fullest disk" figure per server.
		foreach ($out as $client => $list) {
			foreach ($list as $hid => $s) {
				$totals = array_filter(array_column($s['disks'], 'total'), fn($v) => $v !== null);
				$out[$client][$hid]['disk_total'] = $totals ? array_sum($totals) : null;
			}
		}
		foreach ($out as $client => $list) {
			$list = array_values($list);
			usort($list, fn($a, $b) => [$a['role'], $a['host']] <=> [$b['role'], $b['host']]);
			$out[$client] = $list;
		}
		return $out;
	}

	/**
	 * A server's colour classes, each from its own figure and the client's thresholds: CPU,
	 * memory, and every disk on its own.
	 */
	public static function classify(array $s, float $warn, float $high): array {
		$s['classes'] = [
			'cpu' => self::usageClass($s['cpu_used'], $warn, $high),
			'mem' => self::usageClass($s['mem_used'], $warn, $high)
		];
		foreach ($s['disks'] as $i => $d) {
			$s['disks'][$i]['class'] = self::usageClass($d['used'], $warn, $high);
		}
		return $s;
	}

	/** The families a single node stands for: ES, Parser, Forwarder and Engine on one machine. */
	public const SINGLE_NODE_FAMILIES = ['es', 'parser', 'fwd', 'engine'];

	/**
	 * A server is a single node when it carries the all-in-one role, or when its roles cover ES,
	 * Parser, Forwarder and Engine together — one box doing all four, whatever roles name it.
	 */
	public static function isSingleNode(array $held): bool {
		if (array_filter($held, fn($r) => !empty($r['exclusive']))) {
			return true;
		}
		$families = array_unique(array_merge(...array_map(fn($r) => Roles::familiesOf($r), $held ?: [['family' => '']])));
		return !array_diff(self::SINGLE_NODE_FAMILIES, $families);
	}

	public static function known(array $it): bool {
		return $it['state'] == ITEM_STATE_NORMAL && $it['lastclock'] != 0 && $it['lastvalue'] !== '';
	}

	public static function usageClass(?float $v, float $warn, float $high): string {
		return $v === null ? '' : ($v >= $high ? 'ep-high' : ($v >= $warn ? 'ep-warn' : ''));
	}
}
