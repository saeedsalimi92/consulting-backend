<?php

namespace App\Services\Sms;

use DateTimeInterface;

final class SmsIrTemplateParameters
{
    public static function otp(string $template, string $code): array
    {
        return [($template === '563305' ? 'CODE' : 'Code') => $code];
    }

    public static function bookingDate(string $template, string $event, DateTimeInterface $startsAt): ?array
    {
        if ($template !== '593073' || $event !== 'confirmed') {
            return null;
        }

        $tehran = \DateTimeImmutable::createFromInterface($startsAt)->setTimezone(new \DateTimeZone('Asia/Tehran'));

        return ['DATE' => $tehran->format('Y/m/d H:i')];
    }
}
