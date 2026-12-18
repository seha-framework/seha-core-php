<?php

declare(strict_types=1);

namespace Seha\Gateway;

/** Signed-in browser sessions of HTML pages. */
interface PageSessions
{
    /** Checks credentials with the quotas and lockout of the login route; returns the subject or throws auth.invalid. */
    public function verify(string $ip, string $email, string $password): string;

    /** Starts a session for $subject and returns the cookie value. */
    public function open(string $subject): string;

    /** The principal of a session, or null when it is unknown, expired or its account is disabled. */
    public function lookup(string $value): ?Principal;

    public function close(string $value): void;
}
