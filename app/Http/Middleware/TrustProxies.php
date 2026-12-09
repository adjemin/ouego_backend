<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * Railway termine le HTTPS sur son proxy, dont l'adresse change : l'API n'est joignable que par lui.
     * Sans ça, les adresses de retour envoyées à l'opérateur de paiement sont générées en http.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies = '*';

    /**
     * X-Forwarded-Host et X-Forwarded-Port sont ignorés : Railway transmet l'hôte public dans Host, et un client
     * pourrait s'en servir pour changer les adresses générées.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_PROTO;
}
