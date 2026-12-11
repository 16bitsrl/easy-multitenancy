<?php

namespace Bit16\EasyMultitenancy\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void identify(string $tenant)
 * @method static void whenIdentified(\Closure $callback)
 * @method static void resume(string $tenant)
 * @method static \Closure leaveForAWhile()
 * @method static string|null tenantOfUser(object $user)
 * @method static void watchEntries()
 * @method static array<int, string> enteredTenants()
 * @method static void beginScope()
 * @method static void endScope(bool $successful = true)
 * @method static array<string, true> containerInstances()
 * @method static void forgetInstancesOfTheApp(array<string, true> $kept)
 * @method static void switchDatabase(string $tenant, string $database)
 * @method static string|null current()
 * @method static string channel(string $name)
 * @method static string centralConnection()
 * @method static void centralRoutes(\Closure $callback)
 * @method static array<string, int> getRecentTenants()
 * @method static string|null id()
 * @method static string|null database()
 * @method static bool exists(string $tenant)
 * @method static bool isValid(string $name)
 * @method static bool isReserved(string $name)
 * @method static string sanitize(string $name)
 * @method static string|null getDatabasePath(string $tenant)
 * @method static array<int, string> all()
 * @method static string backup(string $tenant)
 * @method static void delete(string $tenant, bool $withFiles = false)
 * @method static void rename(string $from, string $to)
 * @method static void forget(bool $keepOpenTransaction = false)
 * @method static void forgetKeepingConfiguration()
 * @method static string baseCookiePath()
 * @method static void scopeQueuedRememberCookies()
 * @method static void flushSessionState()
 * @method static array<int, string> tenantDisks()
 * @method static bool holdsAppFiles(array<string, mixed> $disk)
 *
 * @see \Bit16\EasyMultitenancy\Managers\TenantManager
 */
class Tenant extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'tenant';
    }
}
