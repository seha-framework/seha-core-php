<?php

declare(strict_types=1);

namespace Seha\Gateway;

interface Authenticator
{
    /** Returns the caller or throws a GatewayError of kind auth.*. */
    public function authenticate(HttpRequest $req): Principal;

    /** Throws a GatewayError of kind csrf.invalid when a cookie-borne call lacks proof. */
    public function checkCsrf(HttpRequest $req, string $routeId): void;
}
