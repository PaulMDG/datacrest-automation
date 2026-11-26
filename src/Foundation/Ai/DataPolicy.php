<?php

namespace Datacrest\Automation\Foundation\Ai;

/**
 * Last line of defence before anything leaves the server: refuses prompts that contain e-mail addresses,
 * international phone numbers or credentials. Prompt builders must not include such data in the first place
 * (no applicants, registrations, users or invoices are ever passed to AI); this check catches mistakes.
 */
final class DataPolicy
{
    private const RULES = [
        'an e-mail address'   => '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
        'a phone number'      => '/\+\d{1,3}[\s\-]?\(?\d{2,4}\)?[\s\-]?\d{3}[\s\-]?\d{3,4}\b/',
        'an API key'          => '/\b(sk-[A-Za-z0-9_\-]{16,}|AIza[0-9A-Za-z_\-]{30,})/',
        'a private key'       => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        'a password field'    => '/\b(password|passwd)\s*[:=]\s*\S+/i',
    ];

    public static function assertClean(string ...$texts): void
    {
        foreach ($texts as $text) {
            foreach (self::RULES as $what => $re) {
                if (preg_match($re, $text)) {
                    throw new DataPolicyException("Prompt refused: it contains {$what}. Personal data and credentials are never sent to AI providers.");
                }
            }
        }
    }
}
