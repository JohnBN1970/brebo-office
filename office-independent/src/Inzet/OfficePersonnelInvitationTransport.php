<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use RuntimeException;
use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;

final class OfficePersonnelInvitationTransport
{
    public static function create(): OfficePersonnelInvitationMail
    {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || getenv('OFFICE_TEST_PERSONNEL_INVITATION_MAIL_ENABLED')
                !== 'enabled'
        ) {
            throw new RuntimeException('Invitation transport disabled');
        }

        $root = dirname(__DIR__, 2);
        $gateway = $root.'/packages/brebo-mail-gateway/src/';

        $dependencies = [
            $root.'/src/Mail/OfficeMailOutgoingPolicy.php',
            $root.'/src/Mail/OfficeMailPostfixTransportAdapter.php',
            $gateway.'Contract/SmtpTransportInterface.php',
            $gateway.'Contract/StdinCommandRunnerInterface.php',
            $gateway.'Infrastructure/NativeStdinCommandRunner.php',
            $gateway.'Infrastructure/PostfixSendmailTransport.php',
            __DIR__.'/OfficePersonnelInvitationMail.php'
        ];

        foreach ($dependencies as $dependency) {
            if (!is_file($dependency)) {
                throw new RuntimeException('Mail transport unavailable');
            }

            require_once $dependency;
        }

        $command = '/usr/sbin/sendmail';

        if (!is_executable($command)) {
            throw new RuntimeException('Mail transport unavailable');
        }

        $runner = new \Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner(
            [$command]
        );

        $transport = new \Brebo\MailGateway\Infrastructure\PostfixSendmailTransport(
            $runner,
            true,
            $command
        );

        return new OfficePersonnelInvitationMail(
            new OfficeMailPostfixTransportAdapter($transport)
        );
    }
}
