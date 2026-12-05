<?php

declare(strict_types=1);

namespace App\Identity;

enum EmployeeFeatureAccessDecision: string
{
    case Allowed = 'allowed';
    case Unauthorized = 'unauthorized';
    case Unavailable = 'feature_not_available';
    case Denied = 'feature_access_denied';
    case EventNotFound = 'event_not_found';
}
