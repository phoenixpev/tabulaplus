<?php

declare(strict_types=1);

namespace Tabula\Portals\Mail;

use Illuminate\Mail\Mailable;
use SensitiveParameter;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;

/**
 * Default inline HTML Mailable delivering a short-lived 6-digit partner portal verification code.
 */
class PartnerPortalOtpMail extends Mailable
{
    public function __construct(
        public readonly PartnerPortalGrantRecord $grant,
        #[SensitiveParameter]
        public readonly string $code,
        public readonly int $ttlSeconds,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'grantId' => $this->grant->id,
            'label' => $this->grant->label,
            'recipient' => $this->grant->maskedEmail(),
            'code' => '[redacted]',
            'ttlSeconds' => $this->ttlSeconds,
        ];
    }

    public function build(): self
    {
        $minutes = max(1, (int) ceil($this->ttlSeconds / 60));
        $subject = trans('tabula::tabula.portal.otp.mail_subject', [
            'label' => $this->grant->label,
        ]);
        $body = trans('tabula::tabula.portal.otp.mail_body', [
            'code' => $this->code,
            'label' => $this->grant->label,
            'minutes' => $minutes,
        ]);

        $html = '<p>'.e($body).'</p>'
            .'<p style="font-size:24px;font-weight:700;letter-spacing:0.25em;font-family:monospace;">'.e($this->code).'</p>';

        return $this->subject($subject)->html($html);
    }
}
