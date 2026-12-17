<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use DomainException;

/** Draft only. No transport; caller supplies the configured, verified Platform origin. */
final class OfficeDealCustomerInvitationMessage
{
    // Agreed contract for the future Platform landing page; no active route yet.
    public const LANDING_PATH='/aanvraag/aanvullen';

    public static function draft(string $portalOrigin,array $issued): array
    {
        $parts=parse_url($portalOrigin);
        if (!is_array($parts)||($parts['scheme']??null)!=='https'||!is_string($parts['host']??null)
            ||isset($parts['user'],$parts['pass'])||isset($parts['user'])||isset($parts['pass'])
            ||isset($parts['query'])||isset($parts['fragment'])||isset($parts['port'])
            ||!in_array($parts['path']??'', ['', '/'],true)
            ||!preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/Di',$parts['host'])
            ||!is_string($issued['token']??null)||!preg_match('/^[a-f0-9]{64}$/D',$issued['token'])
            ||!is_string($issued['recipient']??null)||filter_var($issued['recipient'],FILTER_VALIDATE_EMAIL)===false
            ||!is_int($issued['expires_at']??null)||$issued['expires_at']<1) {
            throw new DomainException('invalid_customer_invitation_draft');
        }
        // Fragment keeps the secret out of the landing HTTP request and ordinary access logs.
        // Platform must remove it after exchanging it via a protected POST and verified identity.
        $link=rtrim($portalOrigin,'/').self::LANDING_PATH.'#uitnodiging='.$issued['token'];
        $date=(new \DateTimeImmutable('@'.$issued['expires_at']))->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i');
        return [
            'recipient'=>$issued['recipient'],
            'subject'=>'Wilt u uw aanvraag bij BREBO aanvullen?',
            'body_text'=>"Beste heer/mevrouw,\n\nHartelijk dank voor uw aanvraag bij BREBO Bouw en Advies.\n\nOm uw aanvraag goed te kunnen voorbereiden, ontvangen wij graag nog enkele aanvullende gegevens. Via onderstaande persoonlijke link kunt u de vragen beantwoorden die voor uw aanvraag van belang zijn. U hoeft niet alles in één keer af te ronden.\n\n".$link."\n\nDeze link is persoonlijk en geldig tot ".$date." uur. Deel de link niet met anderen. Heeft u bepaalde informatie nog niet? Dat is geen probleem; geef dit aan in de vragenlijst.\n\nAlvast hartelijk dank voor uw medewerking. Heeft u een vraag, dan helpen wij u graag verder.\n\nMet vriendelijke groet,\nBREBO Bouw en Advies",
        ];
    }
}
