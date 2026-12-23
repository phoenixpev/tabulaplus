<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Automations\Channels\MailDeliveryChannel;
use Tabula\Automations\Channels\NotificationDeliveryChannel;
use Tabula\Automations\Channels\SlackDeliveryChannel;
use Tabula\Automations\Channels\StorageDropDeliveryChannel;
use Tabula\Automations\Channels\TeamsDeliveryChannel;
use Tabula\Automations\Channels\WebhookDeliveryChannel;
use Tabula\Contracts\DeliveryChannelDriver;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;

/**
 * Resolves built-in and application-registered DeliveryChannelDriver instances.
 */
final class DeliveryChannelManager extends AbstractDriverManager
{
    /** @var list<string> */
    private const OPT_IN_CHANNELS = ['slack', 'teams', 'webhook', 'storage_drop'];

    public function driver(string $channel): DeliveryChannelDriver
    {
        $tabula = $this->resolveTabulaManager();
        $extensions = $tabula->deliveryChannelExtensions();
        $driverConfig = $this->driverConfig('tabula.automations.channels', $channel);

        $custom = $this->resolveCustomExtension(
            $extensions,
            $channel,
            DeliveryChannelDriver::class,
            'delivery channel',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        if (in_array($channel, self::OPT_IN_CHANNELS, true) && ! ContainerConfig::bool("tabula.automations.channels.{$channel}.enabled", false)) {
            throw new InvalidArgumentException("Delivery channel [{$channel}] is disabled.");
        }

        if (array_key_exists('enabled', $driverConfig) && $driverConfig['enabled'] === false) {
            throw new InvalidArgumentException("Delivery channel [{$channel}] is disabled.");
        }

        $configuredClass = $driverConfig['driver'] ?? null;

        if (is_string($configuredClass) && $configuredClass !== '' && class_exists($configuredClass)) {
            $instance = Container::getInstance()->make($configuredClass);

            if ($instance instanceof DeliveryChannelDriver) {
                return $instance;
            }
        }

        return match ($channel) {
            'mail' => new MailDeliveryChannel,
            'notification' => new NotificationDeliveryChannel,
            'slack' => new SlackDeliveryChannel,
            'teams' => new TeamsDeliveryChannel,
            'webhook' => new WebhookDeliveryChannel,
            'storage_drop' => new StorageDropDeliveryChannel,
            default => throw new InvalidArgumentException("Unsupported delivery channel [{$channel}]."),
        };
    }

    public function has(string $channel): bool
    {
        $tabula = $this->resolveTabulaManager();

        if (isset($tabula->deliveryChannelExtensions()[$channel])) {
            return true;
        }

        if (in_array($channel, ['mail', 'notification'], true)) {
            return true;
        }

        if (in_array($channel, self::OPT_IN_CHANNELS, true)) {
            return ContainerConfig::bool("tabula.automations.channels.{$channel}.enabled", false);
        }

        $explicitEnabled = ContainerConfig::get("tabula.automations.channels.{$channel}.enabled");
        if ($explicitEnabled === false) {
            return false;
        }

        $configured = ContainerConfig::nullableString("tabula.automations.channels.{$channel}.driver");

        return $configured !== null && class_exists($configured);
    }

    /**
     * Resolve multiple configured channels, skipping unknown keys cleanly.
     *
     * @param  list<string>  $channelKeys
     * @return list<DeliveryChannelDriver>
     */
    public function resolveMany(array $channelKeys): array
    {
        $resolved = [];
        $seen = [];

        foreach ($channelKeys as $key) {
            if ($key === '' || isset($seen[$key]) || ! $this->has($key)) {
                continue;
            }

            $seen[$key] = true;
            $resolved[] = $this->driver($key);
        }

        return $resolved;
    }
}
