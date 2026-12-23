<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;
use RuntimeException;

final class OfficeProductionRecoveryMail
{
    public function __construct(
        private readonly OfficeMailPostfixTransportAdapter $transport
    ) {}

    public function send(string $recipient, string $token): string
    {
        if (getenv('OFFICE_PRODUCTION_PASSWORD_RESET_ENABLED')
            !== 'enabled') {
            throw new RuntimeException('Password recovery disabled');
        }

        $sender = getenv('OFFICE_PASSWORD_RESET_SENDER');

        if (!is_string($sender)
            || !filter_var($sender, FILTER_VALIDATE_EMAIL)
            || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new RuntimeException('Invalid recovery mail');
        }

        $url = 'https://office.brebobv.nl/office/wachtwoord-herstellen?token='
            . rawurlencode($token);

        return $this->transport->send([
            'from' => $sender,
            'to' => $recipient,
            'subject' => 'CompanyControl - Wachtwoord herstellen',
            'text' => "Beste gebruiker,\n\n"
                . "Er is een verzoek ingediend om uw wachtwoord "
                . "opnieuw in te stellen.\n\n"
                . $url . "\n\n"
                . "Deze link is 30 minuten geldig en eenmalig bruikbaar.\n"
                . "Heeft u dit niet aangevraagd? Negeer dan deze e-mail.\n\n"
                . "CompanyControl | BREBO",
        ]);
    }
}
