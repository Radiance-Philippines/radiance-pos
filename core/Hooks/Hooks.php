<?php
namespace Radiance\Hooks;

use Radiance\Grants;
use Radiance\Support;

/**
 * The shop's incoming webhooks (#382, migration 0061): the hooks themselves (rpos_hooks) and what they answered
 * (rpos_hook_deliveries). The page is Office > Webhooks (modules/webhooks), the address that receives is
 * POST <shop>/hooks/<hook id> (modules/hooks, core/Hooks/Receiver), what a payload becomes is core/Hooks/Actions.
 *
 * Who may manage them: whoever has the Employees permission (the shop's owner or an admin), never Radiance support: the
 * same people as Office > Phones and Devices. A hook can put a held sale on a register and a notice on every employee's
 * board, so it is theirs alone; no new permission row is needed.
 *
 * The secret is sealed with the shop's ENCRYPTION_KEY (modules/config/lib/Crypt, as the SMTP password is) and is shown once, when
 * the hook is made or its secret rotated; a shop without a key cannot make a hook (key_missing).
 */
final class Hooks
{
    /** How long a delivery is kept (tools/live-prune.php) */
    public const KEEP_DAYS = 30;
    public const KINDS = ['generic'];
    public const AUTH = ['hmac', 'bearer'];
    public const STATUSES = ['stored', 'done', 'failed', 'ignored'];

    public static function may(object $db, int $person_id): bool
    {
        return $person_id > 0 && Grants::has_module($db, $person_id, 'employees') && !Support::is($db, $person_id);
    }

    /** The shop's key for sealing secrets ('' when it has none) */
    public static function key(): string
    {
        require_once dirname(__DIR__, 2) . '/modules/config/lib/Crypt.php';

        return \RposConfig\Crypt::key();
    }

    /** @return array<string, mixed>|null */
    public static function find(object $db, string $hook_id): ?array
    {
        return $db->row('SELECT * FROM {rpos_hooks} WHERE hook_id = :id', ['id' => $hook_id]);
    }

    /** The plain secret of a hook row, or null when it cannot be opened (no key, another key, blank after staging) */
    public static function secret(array $hook): ?string
    {
        $key = self::key();
        $stored = (string) ($hook['secret'] ?? '');
        if ($key === '' || $stored === '') {
            return null;
        }

        return \RposConfig\Crypt::decrypt($stored, $key);
    }

    /** A stored time (the shop's own, Y-m-d H:i:s) in the shop's date and time format; '' for none */
    public static function when(?string $at): string
    {
        $d = is_string($at) && $at !== '' ? \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

        return $d === false ? '' : $d->format(str_replace(':s', '', \Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i A')));
    }

    public static function new_id(): string
    {
        return bin2hex(random_bytes(12));
    }

    public static function new_secret(): string
    {
        return 'rpwh_' . bin2hex(random_bytes(24));
    }

    /** The address a provider posts to */
    public static function url(string $hook_id): string
    {
        return rtrim(defined('BASE_URL') ? (string) BASE_URL : '/', '/') . '/hooks/' . $hook_id;
    }

    /**
     * A form's fields checked: name, auth mode, action and the mapping. $post: the form (name, auth_mode, action,
     * map_<field>). Each error is [language key, [args]] under its field.
     * @param array<string, mixed> $post
     * @param callable(int): bool $employee whether a person id is an employee of the shop
     * @return array{values: array{name: string, auth_mode: string, action: string, mapping: array<string, mixed>}, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function check(array $post, callable $employee): array
    {
        $errors = [];
        $text = static fn (string $field): string => is_string($post[$field] ?? null) ? trim($post[$field]) : '';
        $name = $text('name');
        if ($name === '') {
            $errors['name'] = ['rpos_hooks_name_required', []];
        } elseif (mb_strlen($name) > 80) {
            $errors['name'] = ['rpos_hooks_name_long', ['80']];
        }
        $auth = $text('auth_mode');
        if (!in_array($auth, self::AUTH, true)) {
            $errors['auth_mode'] = ['rpos_hooks_auth_required', []];
        }
        $action = $text('action');
        $mapping = [];
        if (!in_array($action, Actions::ALL, true)) {
            $errors['action'] = ['rpos_hooks_action_required', []];
        } else {
            foreach (Actions::FIELDS[$action] as $field => [$required, $is_path]) {
                $value = $text('map_' . $field);
                if ($value === '') {
                    if ($required) {
                        $errors['map_' . $field] = ['rpos_hooks_map_required', []];
                    }
                    continue;
                }
                if (!$is_path) {
                    if (!ctype_digit($value) || !$employee((int) $value)) {
                        $errors['map_' . $field] = ['rpos_hooks_map_not_employee', []];
                    } else {
                        $mapping[$field] = (int) $value;
                    }
                    continue;
                }
                if (!Path::valid($value)) {
                    $errors['map_' . $field] = ['rpos_hooks_map_bad_path', []];
                    continue;
                }
                $mapping[$field] = $value;
            }
        }

        return ['values' => ['name' => $name, 'auth_mode' => $auth, 'action' => $action, 'mapping' => $mapping], 'errors' => $errors];
    }

    /**
     * A new hook: returns its id and its secret (shown once, never kept in the clear)
     * @param array{name: string, auth_mode: string, action: string, mapping: array<string, mixed>} $values
     * @return array{hook_id: string, secret: string}
     */
    public static function create(object $db, array $values, int $by, ?int $now = null): array
    {
        $key = self::key();
        if ($key === '') {
            throw new \RuntimeException('radiance-pos: no encryption key');
        }
        require_once dirname(__DIR__, 2) . '/modules/config/lib/Crypt.php';
        $secret = self::new_secret();
        $id = self::new_id();
        $at = date('Y-m-d H:i:s', $now ?? time());
        $db->insert('rpos_hooks', [
            'hook_id' => $id,
            'name' => $values['name'],
            'kind' => 'generic',
            'secret' => \RposConfig\Crypt::encrypt($secret, $key),
            'auth_mode' => $values['auth_mode'],
            'enabled' => 1,
            'action' => $values['action'],
            'mapping' => (string) json_encode($values['mapping'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_by' => $by,
            'created_at' => $at,
            'secret_at' => $at,
        ]);

        return ['hook_id' => $id, 'secret' => $secret];
    }

    /**
     * The hook's name, auth mode, action and mapping changed (its secret stays unless the mode changed: a bearer
     * token and a signing secret are not the same kind of secret, so changing the mode rotates it; returns the new
     * secret then, else null)
     * @param array{name: string, auth_mode: string, action: string, mapping: array<string, mixed>} $values
     */
    public static function change(object $db, array $hook, array $values, ?int $now = null): ?string
    {
        $row = ['name' => $values['name'], 'auth_mode' => $values['auth_mode'], 'action' => $values['action'],
            'mapping' => (string) json_encode($values['mapping'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        $db->update('rpos_hooks', $row, 'hook_id = :id', ['id' => $hook['hook_id']]);

        return $values['auth_mode'] !== (string) $hook['auth_mode'] ? self::rotate($db, (string) $hook['hook_id'], $now) : null;
    }

    /** A new secret for the hook (the old one stops working at once); returns it, to be shown once */
    public static function rotate(object $db, string $hook_id, ?int $now = null): string
    {
        $key = self::key();
        if ($key === '') {
            throw new \RuntimeException('radiance-pos: no encryption key');
        }
        require_once dirname(__DIR__, 2) . '/modules/config/lib/Crypt.php';
        $secret = self::new_secret();
        $db->update('rpos_hooks', ['secret' => \RposConfig\Crypt::encrypt($secret, $key), 'secret_at' => date('Y-m-d H:i:s', $now ?? time())], 'hook_id = :id', ['id' => $hook_id]);

        return $secret;
    }

    public static function set_enabled(object $db, string $hook_id, bool $on): void
    {
        $db->update('rpos_hooks', ['enabled' => $on ? 1 : 0], 'hook_id = :id', ['id' => $hook_id]);
    }

    /** The hook and its deliveries gone (the foreign key's cascade, written out so the file does not depend on its pragma) */
    public static function delete(object $db, string $hook_id): void
    {
        $db->transaction(static function (object $db) use ($hook_id): void {
            $db->exec('DELETE FROM {rpos_hook_deliveries} WHERE hook_id = :id', ['id' => $hook_id]);
            $db->exec('DELETE FROM {rpos_hook_nonces} WHERE hook_id = :id', ['id' => $hook_id]);
            $db->exec('DELETE FROM {rpos_hook_rate} WHERE hook_id = :id', ['id' => $hook_id]);
            $db->exec('DELETE FROM {rpos_hooks} WHERE hook_id = :id', ['id' => $hook_id]);
        });
    }

    public static function count(object $db): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM {rpos_hooks}');
    }

    /**
     * One page of hooks, newest first, each with its number of deliveries
     * @return list<array<string, mixed>>
     */
    public static function page(object $db, int $limit, int $offset): array
    {
        return $db->select('SELECT h.hook_id, h.name, h.kind, h.auth_mode, h.enabled, h.action, h.mapping, h.created_by, h.created_at, h.secret_at, h.last_delivery_at,
                (SELECT COUNT(*) FROM {rpos_hook_deliveries} d WHERE d.hook_id = h.hook_id) AS deliveries,
                (SELECT COUNT(*) FROM {rpos_hook_deliveries} d WHERE d.hook_id = h.hook_id AND d.status = \'failed\') AS failed
            FROM {rpos_hooks} h ORDER BY h.created_at DESC, h.hook_id LIMIT :limit OFFSET :offset', ['limit' => $limit, 'offset' => $offset]);
    }

    public static function delivery_count(object $db, string $hook_id, string $status = ''): int
    {
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            return (int) $db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries} WHERE hook_id = :id AND status = :s', ['id' => $hook_id, 's' => $status]);
        }

        return (int) $db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries} WHERE hook_id = :id', ['id' => $hook_id]);
    }

    /**
     * One page of a hook's deliveries, newest first (the body is not read for the list)
     * @return list<array<string, mixed>>
     */
    public static function deliveries(object $db, string $hook_id, int $limit, int $offset, string $status = ''): array
    {
        $params = ['id' => $hook_id, 'limit' => $limit, 'offset' => $offset];
        $where = 'hook_id = :id';
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where .= ' AND status = :s';
            $params['s'] = $status;
        }

        return $db->select('SELECT delivery_id, hook_id, received_at, ip, signature_ok, status, result, action_ref, replayed_at, LENGTH(body) AS size
            FROM {rpos_hook_deliveries} WHERE ' . $where . ' ORDER BY delivery_id DESC LIMIT :limit OFFSET :offset', $params);
    }

    /** @return array<string, mixed>|null */
    public static function delivery(object $db, int $delivery_id): ?array
    {
        return $db->row('SELECT * FROM {rpos_hook_deliveries} WHERE delivery_id = :id', ['id' => $delivery_id]);
    }

    /** The delivery the mapping form tests against: the hook's last one that has a body */
    public static function last_body(object $db, string $hook_id): ?array
    {
        return $db->row("SELECT delivery_id, headers, body FROM {rpos_hook_deliveries} WHERE hook_id = :id AND body <> '' ORDER BY delivery_id DESC LIMIT 1", ['id' => $hook_id]);
    }

    /**
     * The nightly clean-up (tools/live-prune.php): deliveries older than KEEP_DAYS, in batches with a pause (a cashier's sale
     * never waits long), and the nonces and counts nothing needs any more. Returns the deliveries removed.
     */
    public static function prune(object $db, ?int $now = null): int
    {
        $now ??= time();
        $before = date('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400);
        $gone = 0;
        do {
            $n = $db->exec('DELETE FROM {rpos_hook_deliveries} WHERE delivery_id IN (SELECT delivery_id FROM {rpos_hook_deliveries} WHERE received_at < :before ORDER BY delivery_id LIMIT 500)', ['before' => $before]);
            $gone += $n;
            if ($n > 0) {
                usleep(20000);
            }
        } while ($n > 0);
        $db->exec('DELETE FROM {rpos_hook_nonces} WHERE at < :old', ['old' => $now - Receiver::NONCE_KEEP]);
        $db->exec('DELETE FROM {rpos_hook_rate} WHERE minute < :old', ['old' => intdiv($now, 60) - 60]);

        return $gone;
    }
}
