<?php

declare(strict_types=1);

namespace Mk\Framework\Jellyfin;

use Mk\Framework\AppSettings;
use Mk\Framework\Database;
use Mk\Framework\ExclusionList;

/** Per-server counterparts to the original installation's exclusion settings. */
final class SecondaryServerExclusions
{
    public const FIELDS = ['monitoring_users', 'notification_users', 'notification_libraries', 'ranking_libraries'];
    private readonly string $key;

    public function __construct(private readonly Database $database, private readonly string $serverId)
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $serverId) !== 1) {
            throw new JellyfinConnectionException('unknown_server');
        }
        $this->key = 'jellyfin_exclusions_' . $serverId;
    }

    /** @return array<string,list<string>> */
    public function read(): array
    {
        $rules = array_fill_keys(self::FIELDS, []);
        if (!$this->database->getPlatform()->tableExists('app_settings')) {
            return $rules;
        }
        $raw = $this->database->getDibi()->select('setting_value')->from('app_settings')
            ->where('setting_key = %s', $this->key)->fetchSingle();
        if ($raw === null) {
            return $rules;
        }
        $stored = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
        foreach (self::FIELDS as $field) {
            $values = $stored[$field] ?? null;
            if (!is_array($values) || !array_is_list($values) || count(array_filter($values, 'is_string')) !== count($values)) {
                throw new \UnexpectedValueException('Invalid Jellyfin exclusion settings.');
            }
            $rules[$field] = $values;
        }
        return $rules;
    }

    /** @param array<string,mixed> $fields */
    public function save(array $fields, int $revision, callable $beforeWrite): void
    {
        $rules = [];
        foreach (self::FIELDS as $field) {
            $input = $fields[$field] ?? null;
            if (!is_string($input) || strlen($input) > 8192) {
                throw new JellyfinConnectionException('invalid_input');
            }
            $rules[$field] = ExclusionList::parseCsv($input);
        }
        $value = json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($value) > 65535) {
            throw new JellyfinConnectionException('invalid_input');
        }
        AppSettings::ensureSchema($this->database);
        $registry = new JellyfinConnectionRepository($this->database, initializeSchema: false);
        $registry->change(function () use ($registry, $revision, $beforeWrite, $value): void {
            $row = $registry->readSecondary($this->serverId);
            if ($row === null || !$row['enabled'] || $row['config_revision'] !== $revision) {
                throw new JellyfinConnectionException('stale_connection');
            }
            $beforeWrite();
            $db = $this->database->getDibi();
            $db->delete('app_settings')->where('setting_key = %s', $this->key)->execute();
            $db->insert('app_settings', ['setting_key' => $this->key, 'setting_value' => $value,
                'updated_at' => date('Y-m-d H:i:s')])->execute();
            $db->update('jellyfin_secondary_connections', ['config_revision' => $revision + 1])
                ->where('id = %s', $this->serverId)->execute();
        }, $this->serverId);
    }
}
