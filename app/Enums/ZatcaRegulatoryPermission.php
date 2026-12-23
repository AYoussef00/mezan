<?php

namespace App\Enums;

enum ZatcaRegulatoryPermission: string
{
    case View = 'view';
    case Evidence = 'evidence';
    case Manage = 'manage';
}
