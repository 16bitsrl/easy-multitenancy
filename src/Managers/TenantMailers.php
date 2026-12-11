<?php

namespace Bit16\EasyMultitenancy\Managers;

use Closure;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Testing\Fakes\Fake;

/**
 * Mailers are built from the configuration of the context that first used
 * them (sender, transport credentials), and kept: an app reading them from
 * the settings of a tenant would send the mail of the next tenants with them.
 * Each context builds its own, with a mail manager resolved again, as the app
 * sets its mail up once the manager is resolved (Cachet). What the app
 * registered on the manager is kept: its transports (Mail::extend()) and the
 * addresses it set on the mailers outside tenants (Mail::alwaysTo()), which
 * become the configuration of those mailers. Fakes from tests are kept.
 *
 * @internal
 */
class TenantMailers
{
    /**
     * The custom transports registered outside tenants (Mail::extend()),
     * given to the mail manager built again for each context.
     *
     * @var array<string, Closure>
     */
    protected array $transports = [];

    /**
     * The container extender giving them to the mail managers.
     */
    protected ?Closure $extender = null;

    /**
     * Let the next context build its own mailers, leaving the central one
     * ($fromCentral) or a tenant.
     */
    public function forget(bool $fromCentral): void
    {
        $app = app();
        $manager = $this->resolved('mail.manager');

        if ($manager instanceof MailManager) {
            // A transport registered in a tenant (with its own key) is its own.
            if ($fromCentral) {
                $this->keepGlobalAddresses($manager);
                $this->transports = array_merge($this->transports, (fn () => $this->customCreators)->call($manager));
            }

            $this->extendMailManager();

            // Code holding this manager builds its mailers again too.
            $manager->forgetMailers();
            $app->forgetInstance('mail.manager');
            Facade::clearResolvedInstance('mail.manager');
        }

        // Built with the theme and paths of the configuration (mail.markdown).
        $app->forgetInstance(Markdown::class);

        // Notification channels hold the mail manager they were built with.
        if ($app->resolved(ChannelManager::class) && ! ($channels = $app->make(ChannelManager::class)) instanceof Fake) {
            $channels->forgetDrivers();
        }
    }

    /**
     * The mail manager of the context being left, with its mailers (what the
     * listeners of a tenant set on them), for giveBack().
     *
     * @return array{0: MailManager, 1: array<string, mixed>}|null
     */
    public function current(): ?array
    {
        $manager = $this->resolved('mail.manager');

        return $manager instanceof MailManager ? [$manager, (fn () => $this->mailers)->call($manager)] : null;
    }

    /**
     * Give back a mail manager kept with current(), unless the test faked the
     * mail meanwhile.
     *
     * @param  array{0: MailManager, 1: array<string, mixed>}  $kept
     */
    public function giveBack(array $kept): void
    {
        if ($this->resolved('mail.manager') instanceof Fake) {
            return;
        }

        [$manager, $mailers] = $kept;

        (fn () => $this->mailers = $mailers)->call($manager);
        app()->instance('mail.manager', $manager);
        Facade::clearResolvedInstance('mail.manager');
    }

    /**
     * Give the transports registered outside tenants to the manager built for
     * the new context, before the app's own callbacks run. Once for each
     * container: Octane serves each request with a copy of the application.
     */
    protected function extendMailManager(): void
    {
        $extender = $this->extender ??= function ($manager) {
            if ($manager instanceof MailManager) {
                foreach ($this->transports as $driver => $creator) {
                    $manager->extend($driver, $creator);
                }
            }

            return $manager;
        };

        // Kept for the managers resolved from now on: Container::extend()
        // would apply it to the manager being dropped only, or resolve a
        // new one right away (before the context it is for).
        (function () use ($extender) {
            if (! in_array($extender, $this->extenders['mail.manager'] ?? [], true)) {
                $this->extenders['mail.manager'][] = $extender;
            }
        })->call(app());
    }

    /**
     * Addresses the app set on mailers outside tenants (Mail::alwaysTo(),
     * alwaysFrom(), alwaysReplyTo(), alwaysReturnPath(): a staging inbox) go
     * to the configuration of those mailers, where Laravel reads the same
     * addresses when it builds a mailer.
     */
    protected function keepGlobalAddresses(MailManager $manager): void
    {
        $legacy = (bool) config('mail.driver');

        foreach ((fn () => $this->mailers)->call($manager) as $name => $mailer) {
            if (! $mailer instanceof Mailer) {
                continue;
            }

            $config = $legacy ? (array) config('mail') : (array) config("mail.mailers.{$name}");

            foreach (['from' => 'from', 'reply_to' => 'replyTo', 'to' => 'to', 'return_path' => 'returnPath'] as $type => $property) {
                // Unset unless an address was set (despite the PHPDoc).
                $address = (new \ReflectionProperty($mailer, $property))->getValue($mailer);
                $configured = Arr::get($config, $type, config("mail.{$type}"));
                $expected = is_array($configured) && isset($configured['address'])
                    ? ($type === 'return_path' ? ['address' => $configured['address']] : ['address' => $configured['address'], 'name' => $configured['name'] ?? null])
                    : null;

                if (is_array($address) && $address !== $expected) {
                    Config::set($legacy ? "mail.{$type}" : "mail.mailers.{$name}.{$type}", $address);
                }
            }
        }
    }

    /**
     * The instance the container holds for an abstract, without resolving it.
     */
    protected function resolved(string $abstract): mixed
    {
        return (fn () => $this->instances[$abstract] ?? null)->call(app());
    }
}
