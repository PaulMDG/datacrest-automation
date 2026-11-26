<?php

namespace Datacrest\Automation\Foundation\Google;

/** Gives a short-lived access token for one Google identity. Tokens are kept in memory only and never logged. */
interface GoogleAuth
{
    /** 'service_account' or 'oauth_owner'. */
    public function mode(): string;

    public function accessToken(): string;

    /** Forget the cached token (after a 401). */
    public function reset(): void;
}
