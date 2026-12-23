<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;
use RuntimeException;

final class OfficePersonnelInvitationMail
{
    public function __construct(
        private readonly OfficeMailPostfixTransportAdapter $transport
    ) {}

    public function send(string $recipient, string $token): string
    {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || getenv('OFFICE_TEST_PERSONNEL_INVITATION_MAIL_ENABLED') !== 'enabled'
        ) {
            throw new RuntimeException('Personnel invitation mail disabled');
        }

        $sender = getenv('OFFICE_TEST_PERSONNEL_INVITATION_SENDER');

        if (
            !is_string($sender)
            || !filter_var($sender, FILTER_VALIDATE_EMAIL)
            || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !preg_match('/^[a-f0-9]{64}$/D', $token)
        ) {
            throw new RuntimeException('Invalid personnel invitation');
        }

        $url = 'https://office-test.brebobv.nl/office-test/account-activeren?token='
            . rawurlencode($token);

        return $this->transport->send([
            'from' => $sender,
            'to' => $recipient,
            'subject' => 'CompanyControl - Uw gebruikersaccount',
            'text' => "Beste medewerker,\n\n"
                . "Er is een CompanyControl-account voor u aangemaakt "
                . "in de testomgeving van BREBO.\n\n"
                . "Via onderstaande link kunt u uw eigen wachtwoord instellen.\n\n"
                . $url . "\n\n"
                . "De link is 48 uur geldig en eenmalig bruikbaar.\n"
                . "Deel deze link niet met anderen.\n\n"
                . "Met vriendelijke groet,\n"
                . "BREBO Bouw en Advies B.V.\n"
                . "CompanyControl"
        ]);
    }
}
