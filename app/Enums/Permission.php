<?php

namespace App\Enums;

/**
 * Droits attribuables aux rôles depuis Administration › Rôles et droits.
 * L'administrateur les a tous, quel que soit le réglage.
 */
enum Permission: string
{
    case VoirFinances = 'voir_finances';

    public function label(): string
    {
        return match ($this) {
            self::VoirFinances => 'Voir les finances',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::VoirFinances => 'Suivi financier (engagé, payé, reste à payer), DRF, exports et chiffres financiers du tableau de bord, pour toutes les directions. Le budget planifié du PTBA reste visible sans ce droit.',
        };
    }

    /**
     * Rôles qui reçoivent le droit à sa création ; ensuite, seul l'écran d'administration le modifie.
     *
     * @return list<Role>
     */
    public function defaultRoles(): array
    {
        return match ($this) {
            self::VoirFinances => [Role::Coordination, Role::DirecteurExecutif, Role::Lecteur],
        };
    }
}
