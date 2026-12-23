<?php

declare(strict_types=1);

namespace Tabula\Portals\Senders;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use SensitiveParameter;
use Tabula\Contracts\PartnerPortalOtpSender;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\Mail\PartnerPortalOtpMail;
use Tabula\Support\ContainerConfig;

/**
 * Sends partner portal OTP verification codes via Laravel Mail using the configured Mailable class.
 */
final class MailPartnerPortalOtpSender implements PartnerPortalOtpSender
{
    public function __construct(
        private readonly ?string $mailClass = null,
    ) {}

    public function send(
        PartnerPortalGrantRecord $grant,
        #[SensitiveParameter]
        string $code,
        int $ttlSeconds,
    ): void {
        $recipient = $grant->recipientEmail;

        if (! is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Partner portal grant must have a valid recipient_email to send an OTP.');
        }

        $configuredClass = $this->mailClass
            ?? ContainerConfig::string('tabula.partner_portals.otp_mail_class', PartnerPortalOtpMail::class);

        if (! class_exists($configuredClass) || ! is_a($configuredClass, Mailable::class, true)) {
            throw new InvalidArgumentException("Configured partner portal OTP mail class [{$configuredClass}] must extend Illuminate\\Mail\\Mailable.");
        }

        /** @var Mailable $mailable */
        $mailable = new $configuredClass($grant, $code, $ttlSeconds);

        Mail::to($recipient)->send($mailable);
    }
}
