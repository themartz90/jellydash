<?php

declare(strict_types=1);

namespace Mk\Framework;

use Mk\Framework\Jellyseerr\JellyseerrClient;
use Mk\Framework\Push\PushDeviceCapability;
use Mk\Framework\Push\PushSubscriptionRepository;

/**
 * Authentication + authorization, owned by the framework (no Aura).
 *
 * Login state lives in a small set of session keys; roles come from the
 * users.role column. Lower role number = more privilege (1 owner … 4 guest).
 */
class Authorization
{
    // Roles (users.role). Lower number = more privilege.
    public const ROLE_OWNER = 1;
    public const ROLE_ADMIN = 2;
    public const ROLE_USER = 3;
    public const ROLE_GUEST = 4;

    public const CAPABILITY_MANAGE_GLOBAL = 'manage_global';
    public const CAPABILITY_ENROLL_PUSH = 'enroll_push';
    public const CAPABILITY_MANAGE_OWN_PUSH = 'manage_own_push';
    public const CAPABILITY_MANAGE_ALL_PUSH = 'manage_all_push';
    public const CAPABILITY_CONTROL_SESSIONS = 'control_sessions';

    private const SESSION_USER = 'auth_user';
    private const SESSION_LOGIN_TIME = 'auth_login_time';
    private const SESSION_LAST_ACTIVITY = 'auth_last_activity';

    public const SESSION_IDLE_TIMEOUT = 3600;        // 1h without requests
    public const SESSION_ABSOLUTE_TIMEOUT = 28800;   // 8h since login
    public const REMEMBER_LIFETIME = 7776000;        // rolling 90 days
    public const REMEMBER_COOKIE = 'jellydash_remember';

    // Fixed valid hash to equalize timing when the user doesn't exist.
    private const DUMMY_HASH = '$2y$10$4wJAscRXRu64tOYV47kYFeV5NalHszH7rNTGJw9/FfWq63lOYrqym';

    private Database $db;
    private \Dibi\Connection $dibi;
    private ?RememberTokenRepository $rememberTokens;
    private LoginThrottle $loginThrottle;
    /** @var \Closure(): int */
    private \Closure $clock;
    /** @var \Closure(string, int): void */
    private \Closure $rememberCookieWriter;
    private ?PushSubscriptionRepository $pushSubscriptions;
    private ?PushDeviceCapability $pushDeviceCapability;

    public function __construct(
        ?Database $db = null,
        ?RememberTokenRepository $rememberTokens = null,
        ?callable $clock = null,
        ?callable $rememberCookieWriter = null,
        ?LoginThrottle $loginThrottle = null,
        ?PushSubscriptionRepository $pushSubscriptions = null,
        ?PushDeviceCapability $pushDeviceCapability = null,
    ) {
        Config::bool('AUTH_ENABLED', false);
        $this->db = $db ?? Container::db();
        $this->dibi = $this->db->getDibi();
        $this->rememberTokens = $rememberTokens;
        $this->loginThrottle = $loginThrottle ?? new LoginThrottle($this->db, $clock);
        $this->clock = $clock !== null ? $clock(...) : static fn (): int => time();
        $this->rememberCookieWriter = $rememberCookieWriter !== null
            ? $rememberCookieWriter(...)
            : $this->writeRememberCookie(...);
        $this->pushSubscriptions = $pushSubscriptions;
        $this->pushDeviceCapability = $pushDeviceCapability;
        $this->enforceTimeouts();

        if (!isset($_SESSION[self::SESSION_USER])) {
            $this->restoreRememberedLogin();
        }
    }

    // --- State -------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function user(): ?array
    {
        return $this->verifiedUser();
    }

    public function isUserLoggedIn(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function getUserData(): array
    {
        return $this->user() ?? [];
    }

    public function role(): ?int
    {
        $user = $this->user();
        return isset($user['role']) ? (int) $user['role'] : null;
    }

    // --- Authorization -----------------------------------------------------

    // True if the user holds at least the given role (numerically <=).
    public function hasRole(int $minimumRole): bool
    {
        $role = $this->role();
        return $role !== null && $role <= $minimumRole;
    }

    public static function isValidRole(int $role): bool
    {
        return $role >= self::ROLE_OWNER && $role <= self::ROLE_GUEST;
    }

    public function can(string $capability): bool
    {
        if (!AuthMode::isEnabled()) {
            return true;
        }

        $user = $this->verifiedUser();
        if ($user === null) {
            return false;
        }

        $role = (int) $user['role'];

        return match ($capability) {
            self::CAPABILITY_CONTROL_SESSIONS => $role === self::ROLE_OWNER,
            self::CAPABILITY_MANAGE_GLOBAL,
            self::CAPABILITY_MANAGE_ALL_PUSH => $role <= self::ROLE_ADMIN,
            self::CAPABILITY_ENROLL_PUSH,
            self::CAPABILITY_MANAGE_OWN_PUSH => $role <= self::ROLE_USER,
            default => false,
        };
    }

    public function isOwner(): bool
    {
        return AuthMode::isEnabled()
            ? $this->hasRole(self::ROLE_OWNER)
            : $this->can(self::CAPABILITY_MANAGE_GLOBAL);
    }

    public function canManageSeerrRequests(?JellyseerrClient $client = null): bool
    {
        return ($client ?? new JellyseerrClient())->isConfigured()
            && $this->can(self::CAPABILITY_MANAGE_GLOBAL)
            && AppSettings::seerrRequestManagement(AuthMode::isEnabled()) === true;
    }

    public function canRemoveSeerrFiles(?JellyseerrClient $client = null): bool
    {
        return $this->canManageSeerrRequests($client)
            && AppSettings::seerrFileRemoval(AuthMode::isEnabled()) === true;
    }

    public function canControlSessions(): bool
    {
        return $this->can(self::CAPABILITY_CONTROL_SESSIONS)
            && AppSettings::sessionControls(AuthMode::isEnabled()) === true;
    }

    public function canConfigureSessionControls(): bool
    {
        return AuthMode::isEnabled()
            ? $this->hasRole(self::ROLE_OWNER)
            : $this->can(self::CAPABILITY_MANAGE_GLOBAL);
    }

    public function canSendGlobalNotificationTest(): bool
    {
        // Keep other open-dashboard capabilities unchanged, but require a
        // signed-in manager before one request alerts every channel.
        return AuthMode::isEnabled() && $this->can(self::CAPABILITY_MANAGE_GLOBAL);
    }

    /** @param array{id: int, username: string, name: string, role: int, auth_generation: int} $user */
    public function signInUserRecord(array $user, bool $remember = false): void
    {
        $this->regenerateId();
        $_SESSION[self::SESSION_USER] = [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'name' => (string) $user['name'],
            'role' => (int) $user['role'],
            'auth_generation' => (int) $user['auth_generation'],
        ];
        $now = $this->now();
        $_SESSION[self::SESSION_LOGIN_TIME] = $now;
        $_SESSION[self::SESSION_LAST_ACTIVITY] = $now;

        if ($remember) {
            $token = $this->tokens()->issueForGeneration((int) $user['id'], (int) $user['auth_generation'], $now, self::REMEMBER_LIFETIME);
            if ($token !== null) {
                $this->setRememberCookie($token, $now + self::REMEMBER_LIFETIME);
            }
        } else {
            $this->clearRememberCookie();
        }
    }

    public function syncOwnAuthGeneration(int $newGeneration): void
    {
        if (isset($_SESSION[self::SESSION_USER]) && is_array($_SESSION[self::SESSION_USER])) {
            $_SESSION[self::SESSION_USER]['auth_generation'] = $newGeneration;
            $_SESSION[self::SESSION_LAST_ACTIVITY] = $this->now();
            $this->regenerateId();
        }
    }

    /** @return array{id: int, username: string, name: string, role: int, auth_generation: int}|null */
    public function verifiedUser(): ?array
    {
        return $this->verifiedUserWithLock(false);
    }

    /** @return array{id: int, username: string, name: string, role: int, auth_generation: int}|null */
    public function verifiedUserForWrite(): ?array
    {
        $this->enforceTimeouts();
        return $this->verifiedUserWithLock(true);
    }

    /** @return array{id: int, username: string, name: string, role: int, auth_generation: int}|null */
    private function verifiedUserWithLock(bool $lock): ?array
    {
        $sessionUser = $_SESSION[self::SESSION_USER] ?? null;
        if (!is_array($sessionUser) || !is_int($sessionUser['id'] ?? null)
            || $sessionUser['id'] < 1 || !is_int($sessionUser['auth_generation'] ?? null)
            || $sessionUser['auth_generation'] < 0) {
            $this->clearLoginSession();
            return null;
        }
        $id = $sessionUser['id'];

        $sql = 'SELECT id, username, name, role, auth_generation FROM users WHERE id = %i LIMIT 1';
        if ($lock && !$this->db->getPlatform()->isSqlite()) {
            $sql .= ' FOR UPDATE';
        }
        try {
            $row = $this->dibi->query($sql, $id)->fetch();
        } catch (\Dibi\DriverException $error) {
            if ($lock && !$this->db->getPlatform()->isSqlite() && (int) $error->getCode() === 1020) {
                // MariaDB 11.6+ (innodb_snapshot_isolation = ON) raises ER_CHECKREAD (1020)
                // when FOR UPDATE encounters a row updated after this transaction's snapshot began.
                $this->clearLoginSession();
                return null;
            }
            throw $error;
        }
        if (!$row || !self::isValidRole((int) $row['role'])
            || (int) $row['auth_generation'] !== $sessionUser['auth_generation']) {
            $this->clearLoginSession();
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'name' => (string) $row['name'],
            'role' => (int) $row['role'],
            'auth_generation' => (int) $row['auth_generation'],
        ];
    }

    // Abort with 403 unless the user holds at least the given role.
    public function requireRole(int $minimumRole): void
    {
        if (!$this->hasRole($minimumRole)) {
            http_response_code(403);
            exit('Forbidden');
        }
    }

    // --- Login / logout ----------------------------------------------------

    // Returns true on success, false on bad credentials / lockout.
    // \Dibi\Exception propagates (handled centrally).
    public function userLogin($username, $password, bool $remember = false): bool
    {
        $username = trim(strtolower((string) $username));
        $ip = Log::userIP();

        $admission = $this->loginThrottle->admit($username, $ip);
        if ($admission === null) {
            Log::logDebugMessage("Login blocked (throttled) -> {$username} / {$ip}", $this);
            return false;
        }

        $outcome = null;
        try {
            $row = $this->dibi->select('*')->from('users')
                ->where('username = %s', $username)->limit(1)->fetch();

            // Use a dummy hash for missing users to avoid revealing their existence.
            $verified = password_verify((string) $password, $row ? (string) $row['password'] : self::DUMMY_HASH);
            if (!$row || !$verified) {
                $outcome = false;
                Log::logDebugMessage("Wrong password attempt -> {$ip}", $this);
                return false;
            }

            if (!self::isValidRole((int) $row['role'])) {
                Log::logErrorMessage('Login refused because the account role is invalid.', self::class);
                return false;
            }
            $outcome = true;
        } finally {
            $finished = $this->loginThrottle->finish($username, $ip, $admission, $outcome);
        }

        if (!$finished) {
            return false;
        }

        // Transparently upgrade legacy hashes to the current algorithm.
        if (password_needs_rehash((string) $row['password'], PASSWORD_DEFAULT)) {
            $this->dibi->update('users', ['password' => password_hash((string) $password, PASSWORD_DEFAULT)])
                ->where('id = %i', $row['id'])->where('password = %s', (string) $row['password'])
                ->where('auth_generation = %i', (int) $row['auth_generation'])->execute();
        }

        $this->regenerateId(); // session fixation defense
        $_SESSION[self::SESSION_USER] = [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'name' => $row['name'],
            'role' => (int) $row['role'],
            'auth_generation' => (int) $row['auth_generation'],
        ];
        $now = $this->now();
        $_SESSION[self::SESSION_LOGIN_TIME] = $now;
        $_SESSION[self::SESSION_LAST_ACTIVITY] = $now;

        $existingToken = $this->rememberCookie();
        if ($existingToken !== '') {
            $this->tokens()->revoke($existingToken);
        }

        if ($remember) {
            $token = $this->tokens()->issueForGeneration((int) $row['id'], (int) $row['auth_generation'], $now, self::REMEMBER_LIFETIME);
            if ($token === null) {
                $this->clearLoginSession();
                $this->clearRememberCookie();
                return false;
            }
            $this->setRememberCookie($token, $now + self::REMEMBER_LIFETIME);
        } else {
            $this->clearRememberCookie();
        }

        return $this->isUserLoggedIn();
    }

    public function userLogout(): bool
    {
        // Logout only removes this browser's authority. It must not need a
        // successful user lookup before it can clear the local session.
        $sessionUser = $_SESSION[self::SESSION_USER] ?? null;
        $userId = is_array($sessionUser) && is_int($sessionUser['id'] ?? null) && $sessionUser['id'] > 0
            ? $sessionUser['id'] : null;
        $deviceCapability = $this->pushDeviceCapability ??= new PushDeviceCapability();
        $deviceCapabilityHash = $deviceCapability->existingHash();
        try {
            if ($deviceCapabilityHash !== null) {
                try {
                    ($this->pushSubscriptions ??= new PushSubscriptionRepository($this->db))
                        ->revokeCurrent($deviceCapabilityHash, $userId, true);
                } catch (\Throwable $e) {
                    Log::logException($e);
                }
            }
            try {
                $token = $this->rememberCookie();
                if ($token !== '') {
                    $this->tokens()->revoke($token);
                }
            } catch (\Throwable $e) {
                Log::logException($e);
            }
        } finally {
            $this->clearLoginSession();
            try {
                if ($deviceCapabilityHash !== null) {
                    try {
                        $deviceCapability->clear();
                    } catch (\Throwable $e) {
                        Log::logException($e);
                    }
                }
                $this->clearRememberCookie();
            } finally {
                $this->regenerateId();
            }
        }
        return true;
    }

    /** Local fallback when authentication cannot even connect to the database. */
    public static function clearLocalAuthentication(): void
    {
        unset($_SESSION[self::SESSION_USER], $_SESSION[self::SESSION_LOGIN_TIME], $_SESSION[self::SESSION_LAST_ACTIVITY]);
        unset($_COOKIE[self::REMEMBER_COOKIE]);
        setcookie(self::REMEMBER_COOKIE, '', self::rememberCookieOptions(time() - 3600));
        try {
            $capability = new PushDeviceCapability();
            if ($capability->existingHash() !== null) {
                $capability->clear();
            }
        } catch (\Throwable $e) {
            Log::logException($e);
        } finally {
            unset($_COOKIE[PushDeviceCapability::COOKIE_NAME]);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
        }
    }

    // --- Internals ---------------------------------------------------------

    // Log the user out if the session is idle or past its absolute lifetime.
    private function enforceTimeouts(): void
    {
        if (!isset($_SESSION[self::SESSION_USER])) {
            return;
        }

        $now = $this->now();
        $idle = $now - (int) ($_SESSION[self::SESSION_LAST_ACTIVITY] ?? $now);
        $age = $now - (int) ($_SESSION[self::SESSION_LOGIN_TIME] ?? $now);

        if ($idle > self::SESSION_IDLE_TIMEOUT || $age > self::SESSION_ABSOLUTE_TIMEOUT) {
            // A remembered browser may immediately establish a fresh session.
            // Only an explicit logout revokes its persistent token.
            $this->clearLoginSession();
            $this->regenerateId();
            return;
        }

        $_SESSION[self::SESSION_LAST_ACTIVITY] = $now;
    }

    private function regenerateId(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    private function restoreRememberedLogin(): void
    {
        $token = $this->rememberCookie();
        if ($token === '') {
            return;
        }

        try {
            $now = $this->now();
            $remembered = $this->tokens()->consume($token, $now, self::REMEMBER_LIFETIME);
            if ($remembered === null) {
                $this->clearRememberCookie();
                return;
            }

            $user = $remembered['user'];
            if (!self::isValidRole((int) $user['role'])) {
                $this->clearRememberCookie();
                return;
            }
            $this->regenerateId();
            $_SESSION[self::SESSION_USER] = [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'name' => (string) $user['name'],
                'role' => (int) $user['role'],
                'auth_generation' => (int) $user['auth_generation'],
            ];
            $_SESSION[self::SESSION_LOGIN_TIME] = $now;
            $_SESSION[self::SESSION_LAST_ACTIVITY] = $now;
            $this->setRememberCookie($remembered['token'], $now + self::REMEMBER_LIFETIME);
        } catch (\Throwable $e) {
            // A database outage should leave the normal login page available
            // without discarding a token that may work again on the next request.
            Log::logException($e);
        }
    }

    private function clearLoginSession(): void
    {
        unset(
            $_SESSION[self::SESSION_USER],
            $_SESSION[self::SESSION_LOGIN_TIME],
            $_SESSION[self::SESSION_LAST_ACTIVITY]
        );
    }

    private function tokens(): RememberTokenRepository
    {
        return $this->rememberTokens ??= new RememberTokenRepository($this->db);
    }

    private function rememberCookie(): string
    {
        return is_string($_COOKIE[self::REMEMBER_COOKIE] ?? null)
            ? trim($_COOKIE[self::REMEMBER_COOKIE])
            : '';
    }

    private function setRememberCookie(string $token, int $expires): void
    {
        ($this->rememberCookieWriter)($token, $expires);
        $_COOKIE[self::REMEMBER_COOKIE] = $token;
    }

    private function clearRememberCookie(): void
    {
        try {
            ($this->rememberCookieWriter)('', $this->now() - 3600);
        } finally {
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        }
    }

    private function writeRememberCookie(string $value, int $expires): void
    {
        setcookie(self::REMEMBER_COOKIE, $value, self::rememberCookieOptions($expires));
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: true, samesite: string} */
    private static function rememberCookieOptions(int $expires): array
    {
        $params = session_get_cookie_params();
        return [
            'expires' => $expires,
            'path' => '/',
            'secure' => $params['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
