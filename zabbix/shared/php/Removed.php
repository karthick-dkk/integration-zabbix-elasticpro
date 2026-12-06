<?php declare(strict_types = 0);

namespace EpShared;

/**
 * A host ElasticPro no longer uses, kept in Zabbix: the one definition of "removed".
 *
 * ElasticPro never deletes a host (nor a user or a user group). Where Cluster Management used to
 * delete a host it made — a client removed, a server whose roles are gone, a twin merged away,
 * the log archive host when the bucket goes — it now sets the host to Not monitored and tags it
 *
 *     elasticpro:removed = <YYYY-MM-DD> <reason>
 *
 * keeping its groups, templates, macros and every value of history. Whoever wants it gone deletes
 * it in Zabbix by hand. A later save that wants the host again (same client, same IP or kind)
 * takes it back: monitored again, the tag dropped, no second host made.
 *
 * Every reader that counts or lists a client's hosts — Cluster Management, the report widgets,
 * Discover, the default credential's "used by" — asks isRemoved() and leaves such a host out, so
 * a removed host is never counted as an active one.
 *
 * Shared: ../../sync-assets.mjs copies this into each module, under that module's namespace.
 */
class Removed {

	/** The tag. Its value is the date and the reason: "2026-12-06 client removed". */
	public const TAG = 'elasticpro:removed';

	public const CLIENT = 'client removed';
	public const ROLE = 'role removed';
	public const MERGED = 'merged';
	public const ULM = 'ULM moved';

	/**
	 * Appended to the value when the host was already Not monitored — left off by an operator —
	 * when it was removed, so taking it back does not switch on a machine somebody had switched off.
	 */
	public const WAS_OFF = '; was already not monitored';

	/** Whether a host (read with selectTags) is one ElasticPro removed and keeps. */
	public static function isRemoved(array $host): bool {
		foreach ($host['tags'] ?? [] as $t) {
			if (($t['tag'] ?? null) === self::TAG) {
				return true;
			}
		}
		return false;
	}

	/** The tag's value, or '' when the host carries none. */
	public static function value(array $host): string {
		foreach ($host['tags'] ?? [] as $t) {
			if (($t['tag'] ?? null) === self::TAG) {
				return (string) ($t['value'] ?? '');
			}
		}
		return '';
	}

	/** The tag for a host removed today (server time) for $reason. */
	public static function tag(string $reason, bool $wasOff = false, ?int $now = null): array {
		return ['tag' => self::TAG, 'value' => date('Y-m-d', $now ?? time()).' '.$reason.($wasOff ? self::WAS_OFF : '')];
	}

	/** Whether the host was already Not monitored when it was removed. */
	public static function wasOff(array $host): bool {
		return substr(self::value($host), -strlen(self::WAS_OFF)) === self::WAS_OFF;
	}

	/** A host's tags without the removed tag: what it carries once taken back. */
	public static function without(array $tags): array {
		return array_values(array_filter($tags, fn($t) => ($t['tag'] ?? null) !== self::TAG));
	}

	/** Only the hosts still in use, keys kept. */
	public static function inUse(array $hosts): array {
		return array_filter($hosts, fn($h) => !self::isRemoved($h));
	}
}
