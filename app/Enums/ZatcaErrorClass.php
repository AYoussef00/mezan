<?php

namespace App\Enums;

/**
 * Why a ZATCA step did not succeed. Drives whether the queue retries.
 */
enum ZatcaErrorClass: string
{
    /** XML could not be built or stored; nothing entered the chain. */
    case LocalGeneration = 'local_generation';

    /** The document could not be signed; nothing entered the chain. */
    case Signing = 'signing';

    /** The request may or may not have reached ZATCA. */
    case NetworkUnknown = 'network_unknown';

    /** ZATCA answered with a 5xx; it may have processed the document. */
    case ServerError = 'server_error';

    /** ZATCA asked us to slow down; it did not process the document. */
    case RateLimited = 'rate_limited';

    /** ZATCA validated the document and refused it. */
    case Validation = 'validation';

    /** The CSID or secret was refused. */
    case Authentication = 'authentication';

    /** ZATCA reports a conflict, e.g. the document was already submitted. */
    case Conflict = 'conflict';

    /** The Clearance API answered 303: clearance is off and the document goes to Reporting. */
    case ClearanceDisabled = 'clearance_disabled';

    /** ZATCA's success answer was incomplete, malformed or did not match the document sent. */
    case InvalidResponse = 'invalid_response';

    /** Any other 4xx answer. */
    case HttpClient = 'http_client';

    /** Production credentials are missing. */
    case MissingCredentials = 'missing_credentials';

    /** The document was chained on a device the company no longer uses. */
    case DeviceChanged = 'device_changed';

    /** The stored signed XML no longer matches its recorded SHA-256. */
    case ArtifactIntegrity = 'artifact_integrity';

    /** Automatic attempts ran out. */
    case RetriesExhausted = 'retries_exhausted';

    /** Copied by a backup restore; it belongs to the original company's EGS and is reconciled there. */
    case RestoredCopy = 'restored_copy';

    /** Issued by a restored company before it onboarded a new EGS unit of its own. */
    case RestoredCompanyRequiresOnboarding = 'restored_company_requires_onboarding';

    /** Refused before sending: the environment or its base URL is not allowed here. Nothing reached ZATCA. */
    case EnvironmentBlocked = 'environment_blocked';

    public function isTransient(): bool
    {
        return in_array($this, [
            self::LocalGeneration,
            self::NetworkUnknown,
            self::ServerError,
            self::RateLimited,
        ], true);
    }
}
