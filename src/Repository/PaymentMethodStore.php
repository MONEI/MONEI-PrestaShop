<?php

namespace PsMonei\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * `monei2_payment_methods` through Db.
 *
 * ⚠️ `list` is a keyword in MySQL and MariaDB: always quote the column names.
 */
class PaymentMethodStore implements PaymentMethodStoreInterface
{
    private const TABLE = _DB_PREFIX_ . 'monei2_payment_methods';

    public function find(string $keyHash): ?array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT `list`, `answered_at`, `result`, `next_call_at` FROM `' . self::TABLE . '` WHERE ' . $this->key($keyHash),
            true,
            false
        );
        if (!is_array($rows)) {
            throw new \RuntimeException('Reading ' . self::TABLE . ' failed');
        }
        if (!$rows) {
            return null;
        }

        $row = $rows[0];
        $list = $row['list'] === null ? null : json_decode((string) $row['list'], true);
        if ($row['list'] !== null && !$this->isList($list)) {
            // Only while the row holds this list: another request may have stored a good one.
            $this->write(
                'DELETE FROM `' . self::TABLE . '` WHERE ' . $this->key($keyHash)
                . ' AND `list` = \'' . pSQL((string) $row['list'], true) . '\''
            );

            return null;
        }

        return [
            'list' => $list,
            'answeredAt' => (int) $row['answered_at'],
            'result' => $row['result'] === null ? null : (string) $row['result'],
            'nextCallAt' => (int) $row['next_call_at'],
        ];
    }

    public function claim(string $keyHash, int $now, int $until): bool
    {
        return $this->write(
            'UPDATE `' . self::TABLE . '` SET `next_call_at` = ' . $until
            . ' WHERE ' . $this->key($keyHash) . ' AND `next_call_at` <= ' . $now
        ) === 1;
    }

    public function saveAnswer(string $keyHash, string $result, ?array $list, int $startedAt, int $nextCallAt): void
    {
        // pSQL() without its second argument strips tags, which would change a name in the list.
        $storedList = $list === null ? 'NULL' : '\'' . pSQL((string) json_encode($list), true) . '\'';

        $this->ensureRow($keyHash);
        $this->write(
            'UPDATE `' . self::TABLE . '` SET `list` = ' . $storedList
            . ', `answered_at` = ' . $startedAt
            . ', `result` = \'' . pSQL($result) . '\''
            . ', `started_at` = ' . $startedAt
            . ', `next_call_at` = ' . $nextCallAt
            . ' WHERE ' . $this->key($keyHash) . ' AND `answered_at` <= ' . $startedAt
        );
    }

    public function saveFailure(string $keyHash, string $result, int $startedAt, int $nextCallAt): void
    {
        $this->ensureRow($keyHash);
        $this->write(
            'UPDATE `' . self::TABLE . '` SET `result` = \'' . pSQL($result) . '\''
            . ', `started_at` = ' . $startedAt
            . ', `next_call_at` = ' . $nextCallAt
            . ' WHERE ' . $this->key($keyHash)
            . ' AND `started_at` <= ' . $startedAt . ' AND `answered_at` <= ' . $startedAt
        );
    }

    private function ensureRow(string $keyHash): void
    {
        $this->write('INSERT IGNORE INTO `' . self::TABLE . '` (`key_hash`) VALUES (\'' . pSQL($keyHash) . '\')');
    }

    private function key(string $keyHash): string
    {
        return '`key_hash` = \'' . pSQL($keyHash) . '\'';
    }

    /**
     * @return int the number of changed rows
     */
    private function write(string $sql): int
    {
        $db = \Db::getInstance();
        if ($db->execute($sql, false) === false) {
            throw new \RuntimeException('Writing ' . self::TABLE . ' failed');
        }

        return (int) $db->Affected_Rows();
    }

    /**
     * @param mixed $list
     */
    private function isList($list): bool
    {
        return is_array($list) && is_array($list['methods'] ?? null) && is_array($list['cardBrands'] ?? null);
    }
}
