<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Migration;

enum PreflightStatus: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Failed = 'failed';
}
