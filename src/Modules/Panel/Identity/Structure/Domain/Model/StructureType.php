<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enumeration of Organizational Structure Node Types.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Model
 */
enum StructureType: string
{
    case HEADQUARTERS = 'headquarters';
    case BRANCH = 'branch';
    case AFFILIATE = 'affiliate';
    case DEPARTMENT = 'department';
    case DIVISION = 'division';
    case DIRECTOR = 'director';
    case MANAGER = 'manager';
    case TEAM = 'team';
    case EMPLOYEE = 'employee';

    /**
     * Returns human-readable default label.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::HEADQUARTERS => 'Headquarters',
            self::BRANCH       => 'Branch',
            self::AFFILIATE    => 'Affiliate',
            self::DEPARTMENT   => 'Department',
            self::DIVISION     => 'Division / Section',
            self::DIRECTOR     => 'Directorship',
            self::MANAGER      => 'Management',
            self::TEAM         => 'Team / Group',
            self::EMPLOYEE     => 'Position / Role',
        };
    }
}
