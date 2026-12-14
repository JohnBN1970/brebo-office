<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

/** Shared presentation readiness. Every controller still authenticates its request. */
final class OfficeMarketingAvailability
{
    public static function crmReady(): bool
    {
        return getenv('OFFICE_BASE_PATH') === '/office-test'
            && getenv('OFFICE_TEST_CRM_ENABLED') === 'enabled'
            && getenv('OFFICE_CRM_AUTH_MODE') === 'session_only'
            && getenv('OFFICE_CRM_SESSION_MODE') === 'enabled'
            && getenv('OFFICE_LOGIN_ENABLED') === 'enabled'
            && getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') === 'enabled';
    }

    public static function enabled(): bool
    {
        return self::crmReady() && getenv('OFFICE_TEST_MARKETING_ENABLED') === 'enabled';
    }

    public static function intakeAttributionReady(): bool
    {
        return self::crmReady() && getenv('OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED') === 'enabled';
    }

    public static function intakeLinkReady(): bool
    {
        return self::intakeAttributionReady() && getenv('OFFICE_CRM_LEADS_WRITE_ENABLED') === 'enabled';
    }

    /** A release cannot declare a new schema installed by setting a UI flag. */
    public static function contentStorageReady(\PDO $db): bool
    {
        if (!self::enabled() || getenv('OFFICE_MARKETING_CONTENT_SCHEMA_VERIFIED') !== 'enabled') return false;
        try {
            $db->query('SELECT content_id,revision,actor_id,content_author_id,project_id,action,state,draft_json,content_hash,reviewed_revision,approved_by,note,created_at FROM office_marketing_content_revisions WHERE 1=0');
            return true;
        } catch (\PDOException) { return false; }
    }

    public static function aiReady(): bool
    {
        $secret = getenv('OFFICE_INTEGRATION_SHARED_SECRET');
        return self::enabled() && getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED') === 'enabled'
            && getenv('OFFICE_MARKETING_AI_CONTRACT') === 'marketing-proposal-v1'
            && is_string($secret) && strlen($secret) >= 24 && function_exists('curl_init');
    }

    /**
     * Reviewed release activation of the read-only CRM projection, called only
     * after index.php has verified the immutable VPS test release, host and TLS.
     * Respect an explicit operator switch, including "disabled". No schema,
     * intake receiver, CRM write permission or outbound transport is enabled.
     */
    public static function activateForVpsTestRouter(): void
    {
        $configured = getenv('OFFICE_TEST_MARKETING_ENABLED');
        if (($configured === false || $configured === '')
            && getenv('OFFICE_VPS_TEST_ROUTER_ENABLED') === 'enabled'
            && getenv('OFFICE_PUBLIC_HOST') === 'office-test.brebobv.nl'
            && self::crmReady()) {
            putenv('OFFICE_TEST_MARKETING_ENABLED=enabled');
        }
    }
}
