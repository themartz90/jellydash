<?php

declare(strict_types=1);

namespace Mk\Framework;

/**
 * Browser-managed account lifecycle and login-mode switching.
 * Works identically on MariaDB (ONLY_FULL_GROUP_BY) and SQLite.
 */
final class AccountService
{
    private Database $database;
    private \Dibi\Connection $dibi;

    public function __construct(?Database $database = null)
    {
        $this->database = $database ?? Container::db();
        $this->dibi = $this->database->getDibi();
    }

    public function hasAnyUsers(): bool
    {
        $this->database->ensureAuthSchema();
        return (int) $this->dibi->select('COUNT(*)')->from('users')->fetchSingle() > 0;
    }

    public function hasAnyOwner(): bool
    {
        $this->database->ensureAuthSchema();
        return (int) $this->dibi->select('COUNT(*)')
            ->from('users')
            ->where('role = %i', Authorization::ROLE_OWNER)
            ->fetchSingle() > 0;
    }

    /**
     * Atomically create the first owner account when zero accounts exist.
     *
     * @return array{id: int, username: string, name: string, role: int, auth_generation: int}
     */
    public function claimFirstOwner(string $username, #[\SensitiveParameter] string $password, string $name = '', bool $enableAuth = true): array
    {
        $this->database->ensureAuthSchema();
        $normalizedUsername = $this->normalizeUsername($username);
        $normalizedName = $this->normalizeName($name, $normalizedUsername);
        $this->assertValidPassword($password);
        $hash = password_hash($password, PASSWORD_DEFAULT);

        $this->beginWriteTransaction();
        try {
            $countSql = $this->database->getPlatform()->isSqlite()
                ? 'SELECT COUNT(*) FROM users'
                : 'SELECT COUNT(*) FROM users FOR UPDATE';
            if ((int) $this->dibi->query($countSql)->fetchSingle() > 0) {
                $this->dibi->rollback();
                throw new AccountException('already_claimed', 409, 'An account already exists.');
            }

            $id = (int) $this->dibi->insert('users', [
                'username' => $normalizedUsername,
                'password' => $hash,
                'name' => $normalizedName,
                'role' => Authorization::ROLE_OWNER,
                'auth_generation' => 0,
            ])->execute(\dibi::IDENTIFIER);

            $this->dibi->commit();
        } catch (AccountException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw $e;
        }

        if ($enableAuth) {
            AppSettings::set(AuthMode::SETTING_KEY, '1');
        }

        return [
            'id' => $id,
            'username' => $normalizedUsername,
            'name' => $normalizedName,
            'role' => Authorization::ROLE_OWNER,
            'auth_generation' => 0,
        ];
    }

    /**
     * @return list<array{id: int, username: string, name: string, role: int, remembered_devices: int}>
     */
    public function listAccounts(): array
    {
        $this->database->ensureAuthSchema();
        $rows = $this->dibi->select('id, username, name, role')
            ->from('users')
            ->orderBy('role')->asc()
            ->orderBy('username')->asc()
            ->fetchAll();

        $now = date('Y-m-d H:i:s', time());
        $tokenRows = $this->dibi->select('user_id, COUNT(*) AS active_count')
            ->from('auth_remember_tokens')
            ->where('expires_at > %s', $now)
            ->groupBy('user_id')
            ->fetchPairs('user_id', 'active_count');

        $accounts = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $accounts[] = [
                'id' => $id,
                'username' => (string) $row['username'],
                'name' => (string) $row['name'],
                'role' => (int) $row['role'],
                'remembered_devices' => (int) ($tokenRows[$id] ?? 0),
            ];
        }

        return $accounts;
    }

    /**
     * @return array{id: int, username: string, name: string, role: int, auth_generation: int}
     */
    public function createAccount(string $username, #[\SensitiveParameter] string $password, string $name, int $role): array
    {
        $this->database->ensureAuthSchema();
        $normalizedUsername = $this->normalizeUsername($username);
        $normalizedName = $this->normalizeName($name, $normalizedUsername);
        $this->assertValidPassword($password);
        if (!Authorization::isValidRole($role)) {
            throw new AccountException('invalid_role', 422, 'Role must be between 1 and 4.');
        }

        try {
            $id = (int) $this->dibi->insert('users', [
                'username' => $normalizedUsername,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'name' => $normalizedName,
                'role' => $role,
                'auth_generation' => 0,
            ])->execute(\dibi::IDENTIFIER);
        } catch (\Dibi\UniqueConstraintViolationException) {
            throw new AccountException('duplicate_username', 409, 'That username is already in use.');
        }

        return [
            'id' => $id,
            'username' => $normalizedUsername,
            'name' => $normalizedName,
            'role' => $role,
            'auth_generation' => 0,
        ];
    }

    public function updateRole(int $targetUserId, int $newRole, ?int $actorUserId = null): int
    {
        $this->database->ensureAuthSchema();
        if (!Authorization::isValidRole($newRole)) {
            throw new AccountException('invalid_role', 422, 'Role must be between 1 and 4.');
        }
        if ($actorUserId !== null && $actorUserId === $targetUserId && $newRole !== Authorization::ROLE_OWNER) {
            throw new AccountException('cannot_demote_self', 409, 'You cannot remove owner access from your own account.');
        }

        $this->beginWriteTransaction();
        try {
            $sql = 'SELECT id, role, auth_generation FROM users WHERE id = %i LIMIT 1';
            if (!$this->database->getPlatform()->isSqlite()) {
                $sql .= ' FOR UPDATE';
            }
            $row = $this->dibi->query($sql, $targetUserId)->fetch();
            if (!$row) {
                $this->dibi->rollback();
                throw new AccountException('not_found', 404, 'Account not found.');
            }

            $currentRole = (int) $row['role'];
            if ($currentRole === Authorization::ROLE_OWNER && $newRole !== Authorization::ROLE_OWNER) {
                if (!$this->hasOtherOwnerLocked($targetUserId)) {
                    $this->dibi->rollback();
                    throw new AccountException('last_owner', 409, 'At least one owner account must remain.');
                }
            }

            if ($currentRole === $newRole) {
                $this->dibi->commit();
                return (int) $row['auth_generation'];
            }

            $this->dibi->query(
                'UPDATE users SET role = %i, auth_generation = auth_generation + 1 WHERE id = %i',
                $newRole,
                $targetUserId
            );
            if ($actorUserId === null || $actorUserId !== $targetUserId) {
                $this->dibi->delete('auth_remember_tokens')->where('user_id = %i', $targetUserId)->execute();
            }
            $newGeneration = (int) $this->dibi->select('auth_generation')
                ->from('users')->where('id = %i', $targetUserId)->fetchSingle();
            $this->dibi->commit();
            return $newGeneration;
        } catch (AccountException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw $e;
        }
    }

    public function resetPassword(int $targetUserId, #[\SensitiveParameter] string $newPassword): int
    {
        $this->database->ensureAuthSchema();
        $this->assertValidPassword($newPassword);

        $this->beginWriteTransaction();
        try {
            $exists = $this->dibi->select('id')->from('users')->where('id = %i', $targetUserId)->fetchSingle();
            if ($exists === null || $exists === false) {
                $this->dibi->rollback();
                throw new AccountException('not_found', 404, 'Account not found.');
            }

            $this->dibi->query(
                'UPDATE users SET password = %s, auth_generation = auth_generation + 1 WHERE id = %i',
                password_hash($newPassword, PASSWORD_DEFAULT),
                $targetUserId
            );
            $this->dibi->delete('auth_remember_tokens')->where('user_id = %i', $targetUserId)->execute();
            $newGeneration = (int) $this->dibi->select('auth_generation')
                ->from('users')->where('id = %i', $targetUserId)->fetchSingle();
            $this->dibi->commit();
            return $newGeneration;
        } catch (AccountException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw $e;
        }
    }

    public function changeOwnPassword(
        int $userId,
        #[\SensitiveParameter] string $currentPassword,
        #[\SensitiveParameter] string $newPassword,
    ): int {
        $this->database->ensureAuthSchema();
        $this->assertValidPassword($newPassword);

        $this->beginWriteTransaction();
        try {
            $row = $this->dibi->select('id, password')->from('users')->where('id = %i', $userId)->limit(1)->fetch();
            if (!$row) {
                $this->dibi->rollback();
                throw new AccountException('not_found', 404, 'Account not found.');
            }
            if (!password_verify($currentPassword, (string) $row['password'])) {
                $this->dibi->rollback();
                throw new AccountException('wrong_password', 422, 'Current password is incorrect.');
            }

            $this->dibi->query(
                'UPDATE users SET password = %s, auth_generation = auth_generation + 1 WHERE id = %i',
                password_hash($newPassword, PASSWORD_DEFAULT),
                $userId
            );
            $this->dibi->delete('auth_remember_tokens')->where('user_id = %i', $userId)->execute();
            $newGeneration = (int) $this->dibi->select('auth_generation')
                ->from('users')->where('id = %i', $userId)->fetchSingle();
            $this->dibi->commit();
            return $newGeneration;
        } catch (AccountException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw $e;
        }
    }

    public function revokeSessions(int $targetUserId): int
    {
        $this->database->ensureAuthSchema();

        $this->beginWriteTransaction();
        try {
            $exists = $this->dibi->select('id')->from('users')->where('id = %i', $targetUserId)->fetchSingle();
            if ($exists === null || $exists === false) {
                $this->dibi->rollback();
                throw new AccountException('not_found', 404, 'Account not found.');
            }

            $this->dibi->query(
                'UPDATE users SET auth_generation = auth_generation + 1 WHERE id = %i',
                $targetUserId
            );
            $this->dibi->delete('auth_remember_tokens')->where('user_id = %i', $targetUserId)->execute();
            $newGeneration = (int) $this->dibi->select('auth_generation')
                ->from('users')->where('id = %i', $targetUserId)->fetchSingle();
            $this->dibi->commit();
            return $newGeneration;
        } catch (AccountException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw $e;
        }
    }

    public function deleteAccount(int $targetUserId, ?int $actorUserId = null): void
    {
        $this->database->ensureAuthSchema();
        if ($actorUserId !== null && $actorUserId === $targetUserId) {
            throw new AccountException('cannot_delete_self', 409, 'You cannot delete your own account.');
        }

        $this->beginWriteTransaction();
        try {
            $sql = 'SELECT id, role FROM users WHERE id = %i LIMIT 1';
            if (!$this->database->getPlatform()->isSqlite()) {
                $sql .= ' FOR UPDATE';
            }
            $row = $this->dibi->query($sql, $targetUserId)->fetch();
            if (!$row) {
                $this->dibi->rollback();
                throw new AccountException('not_found', 404, 'Account not found.');
            }

            if ((int) $row['role'] === Authorization::ROLE_OWNER && !$this->hasOtherOwnerLocked($targetUserId)) {
                $this->dibi->rollback();
                throw new AccountException('last_owner', 409, 'At least one owner account must remain.');
            }

            $this->dibi->delete('auth_remember_tokens')->where('user_id = %i', $targetUserId)->execute();
            if ($this->database->getPlatform()->tableExists('push_subscriptions')
                && $this->database->getPlatform()->columnExists('push_subscriptions', 'user_id')) {
                $this->dibi->delete('push_subscriptions')->where('user_id = %i', $targetUserId)->execute();
            }
            $this->dibi->delete('users')->where('id = %i', $targetUserId)->execute();
            $this->dibi->commit();
        } catch (AccountException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->safeRollback();
            throw $e;
        }
    }

    public function setLoginEnabled(bool $enabled, ?int $actorUserId = null, #[\SensitiveParameter] ?string $confirmPassword = null): void
    {
        $this->database->ensureAuthSchema();
        if ($enabled) {
            if (!$this->hasAnyOwner()) {
                throw new AccountException('owner_required', 409, 'Create an owner account before enabling login.');
            }
            AppSettings::set(AuthMode::SETTING_KEY, '1');
            return;
        }

        if (AuthMode::envEnforcesLogin()) {
            throw new AccountException('env_locked', 409, 'Login is locked on by AUTH_ENABLED=true in the server environment.');
        }

        if ($actorUserId === null || $confirmPassword === null) {
            throw new AccountException('wrong_password', 422, 'Confirm your password to turn off login.');
        }

        $row = $this->dibi->select('password')->from('users')->where('id = %i', $actorUserId)->limit(1)->fetch();
        if (!$row || !password_verify($confirmPassword, (string) $row['password'])) {
            throw new AccountException('wrong_password', 422, 'Current password is incorrect.');
        }

        AppSettings::set(AuthMode::SETTING_KEY, '0');
    }

    private function normalizeUsername(string $username): string
    {
        $value = trim(strtolower($username));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{1,49}$/D', $value) !== 1) {
            throw new AccountException('invalid_username', 422, 'Use 2 to 50 lowercase letters, numbers, dots, underscores, or hyphens.');
        }

        return $value;
    }

    private function normalizeName(string $name, string $fallbackUsername): string
    {
        $value = trim($name);
        if ($value === '') {
            $value = ucfirst($fallbackUsername);
        }
        if (mb_strlen($value, 'UTF-8') > 80) {
            throw new AccountException('invalid_name', 422, 'Display name must be 80 characters or fewer.');
        }

        return $value;
    }

    private function assertValidPassword(#[\SensitiveParameter] string $password): void
    {
        if (strlen($password) < Database::MIN_PASSWORD_LENGTH || strlen($password) > 256) {
            throw new AccountException('invalid_password', 422, 'Password must be between 8 and 256 characters.');
        }
    }

    private function hasOtherOwnerLocked(int $excludeUserId): bool
    {
        $sql = 'SELECT COUNT(*) FROM users WHERE role = %i AND id <> %i';
        if (!$this->database->getPlatform()->isSqlite()) {
            $sql .= ' FOR UPDATE';
        }

        return (int) $this->dibi->query($sql, Authorization::ROLE_OWNER, $excludeUserId)->fetchSingle() > 0;
    }

    private function beginWriteTransaction(): void
    {
        if ($this->database->getPlatform()->isSqlite()) {
            $this->dibi->query('BEGIN IMMEDIATE');
            return;
        }
        $this->dibi->begin();
    }

    private function safeRollback(): void
    {
        try {
            $this->dibi->rollback();
        } catch (\Throwable) {
            // Preserve the original failure.
        }
    }
}
