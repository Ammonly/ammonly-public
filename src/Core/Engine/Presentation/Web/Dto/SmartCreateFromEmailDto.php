<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /htmx/engine/emails/{id}/smart-create`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class SmartCreateFromEmailDto
{
    private const array BOOLEAN_FLAG_VALUES = [0, 1, '0', '1', true, false, ''];

    public function __construct(
        #[Data('target_module')]
        #[Regex('/^[a-z][a-z0-9_.]{0,63}$/', message: 'Invalid target module identifier.', skipOnEmpty: true)]
        public ?string $targetModule = null,
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $subject = null,
        #[Length(max: 65535, skipOnEmpty: true)]
        public ?string $description = null,
        #[Data('from_email')]
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $fromEmail = null,
        #[Data('first_name')]
        #[Length(max: 128, skipOnEmpty: true)]
        public ?string $firstName = null,
        #[Data('last_name')]
        #[Length(max: 128, skipOnEmpty: true)]
        public ?string $lastName = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $phone = null,
        #[Data('company_name')]
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $companyName = null,
        #[Data('company_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public int|string|null $companyId = null,
        #[Data('contact_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public int|string|null $contactId = null,
        #[Data('contract_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public int|string|null $contractId = null,
        #[Data('project_id')]
        #[Integer(min: 0, skipOnEmpty: true)]
        public int|string|null $projectId = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $priority = null,
        #[Data('is_sync_enabled')]
        #[In(self::BOOLEAN_FLAG_VALUES, strict: true, skipOnEmpty: new WhenNull())]
        public int|string|bool|null $isSyncEnabled = null,
    ) {
    }

    /** Resolves target module name, defaulting to `tickets` when omitted. */
    public function resolveTargetModule(): string
    {
        return ($this->targetModule !== null && $this->targetModule !== '')
            ? $this->targetModule
            : 'tickets';
    }

    /**
     * Converts validated fields into the whitelisted override array for `EmailSmartRecordExtractorService`.
     *
     * @return array<string, mixed>
     */
    public function toOverridesArray(): array
    {
        $strings = [
            'subject'      => $this->subject,
            'description'  => $this->description,
            'from_email'   => $this->fromEmail,
            'first_name'   => $this->firstName,
            'last_name'    => $this->lastName,
            'phone'        => $this->phone,
            'company_name' => $this->companyName,
            'priority'     => $this->priority,
        ];
        $overrides = array_filter($strings, static fn(?string $val): bool => $val !== null && $val !== '');

        foreach ([
            'company_id'  => $this->companyId,
            'contact_id'  => $this->contactId,
            'contract_id' => $this->contractId,
            'project_id'  => $this->projectId,
        ] as $key => $idVal) {
            if ($idVal !== null && $idVal !== '') {
                $overrides[$key] = (int) $idVal;
            }
        }

        if ($this->isSyncEnabled !== null && $this->isSyncEnabled !== '') {
            $overrides['is_sync_enabled'] = (int) (bool) (is_string($this->isSyncEnabled)
                ? (int) $this->isSyncEnabled
                : $this->isSyncEnabled);
        }

        return $overrides;
    }
}
