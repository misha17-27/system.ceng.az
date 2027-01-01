<?php

namespace App\Support;

enum Role: string
{
    case Director = 'director';
    case Admin = 'admin';
    case Manager = 'manager';
    case Estimator = 'estimator';
    case Foreman = 'foreman';
    case Buyer = 'buyer';
    case Storekeeper = 'storekeeper';
    case Finance = 'finance';
    case Customer = 'customer';

    public function label(): string
    {
        return match ($this) {
            self::Director => 'Şirkət rəhbəri',
            self::Admin => 'Administrator',
            self::Manager => 'Layihə rəhbəri',
            self::Estimator => 'Smeta mühəndisi',
            self::Foreman => 'İş icraçısı',
            self::Buyer => 'Satınalma mütəxəssisi',
            self::Storekeeper => 'Anbardar',
            self::Finance => 'Maliyyə əməkdaşı',
            self::Customer => 'Sifarişçi',
        };
    }

    /** What the instruction of this role is called in docs/tehvil and in its address, see Guide. */
    public function guide(): string
    {
        return match ($this) {
            self::Director => 'rehber',
            self::Admin => 'administrator',
            self::Manager => 'layihe-rehberi',
            self::Estimator => 'smeta-muhendisi',
            self::Foreman => 'is-icracisi',
            self::Buyer => 'satinalma',
            self::Storekeeper => 'anbardar',
            self::Finance => 'maliyye',
            self::Customer => 'sifarisci',
        };
    }
}
