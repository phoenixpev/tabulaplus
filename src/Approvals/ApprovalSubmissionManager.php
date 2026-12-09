<?php

declare(strict_types=1);

namespace Tabula\Approvals;

use Closure;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Approvals\SubmissionDrivers\CallbackApprovalSubmissionDriver;
use Tabula\Approvals\SubmissionDrivers\ChainApprovalSubmissionDriver;
use Tabula\Approvals\SubmissionDrivers\NullApprovalSubmissionDriver;
use Tabula\Approvals\SubmissionDrivers\StatusTransitionSubmissionDriver;
use Tabula\Contracts\ApprovalSubmissionDriver;
use Tabula\Exceptions\ApprovalSubmissionException;
use Tabula\Support\AbstractDriverManager;
use Tabula\TabulaManager;

/**
 * Resolves built-in (chain, status, callback, null) and custom ApprovalSubmissionDriver extensions.
 */
final class ApprovalSubmissionManager extends AbstractDriverManager
{
    public function __construct(
        ?TabulaManager $tabula = null,
        private readonly ?ApprovalEngine $engine = null,
    ) {
        parent::__construct($tabula);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $name = null, array $options = []): ApprovalSubmissionDriver
    {
        $driverName = $name ?? $this->configString('tabula.approvals.submission_driver', 'chain');
        $tabula = $this->resolveTabulaManager();
        $driverConfig = array_merge(
            $this->driverConfig('tabula.approvals.submission_drivers', $driverName),
            $options,
        );

        $custom = $this->resolveCustomExtension(
            $tabula->approvalSubmissionDriverExtensions(),
            $driverName,
            ApprovalSubmissionDriver::class,
            'approval submission driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'chain' => new ChainApprovalSubmissionDriver($this->resolveEngine(), $driverConfig),
            'status' => new StatusTransitionSubmissionDriver($driverConfig),
            'callback' => $this->buildCallbackDriver($driverConfig),
            'null' => new NullApprovalSubmissionDriver,
            default => throw new InvalidArgumentException("Unsupported approval submission driver [{$driverName}]."),
        };
    }

    /**
     * Validate an external approval URL to strictly allow only http:// or https:// schemes.
     */
    public static function validateExternalUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        $scheme = parse_url($trimmed, PHP_URL_SCHEME);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw ApprovalSubmissionException::invalidExternalUrl($trimmed);
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            throw ApprovalSubmissionException::invalidExternalUrl($trimmed);
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function buildCallbackDriver(array $config): CallbackApprovalSubmissionDriver
    {
        $submit = $config['submit'] ?? null;

        if (! $submit instanceof Closure) {
            throw new InvalidArgumentException('Callback submission driver requires a "submit" Closure option.');
        }

        $withdraw = ($config['withdraw'] ?? null) instanceof Closure ? $config['withdraw'] : null;
        $canSubmit = ($config['can_submit'] ?? null) instanceof Closure ? $config['can_submit'] : null;
        $transactional = array_key_exists('transactional', $config) ? (bool) $config['transactional'] : true;

        return new CallbackApprovalSubmissionDriver($submit, $withdraw, $canSubmit, $transactional);
    }

    private function resolveEngine(): ApprovalEngine
    {
        if ($this->engine !== null) {
            return $this->engine;
        }

        $container = Container::getInstance();

        return $container->bound(ApprovalEngine::class)
            ? $container->make(ApprovalEngine::class)
            : new ApprovalEngine;
    }
}
