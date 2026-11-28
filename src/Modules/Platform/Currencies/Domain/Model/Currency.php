<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Currency Domain Entity.
 */
final class Currency
{
    private string $code;

    public function __construct(
        private ?int $id,
        string $code,
        private string $name,
        private string $symbol,
        private float $exchangeRate = 1.0,
        private ?string $nbpTableNo = null,
        private ?string $effectiveDate = null,
        private bool $isBase = false,
        private bool $isActive = true,
        private int $sortOrder = 10
    ) {
        $this->code = strtoupper($code);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSymbol(): string
    {
        return $this->symbol;
    }

    public function getExchangeRate(): float
    {
        return $this->exchangeRate;
    }

    public function setExchangeRate(float $rate): void
    {
        $this->exchangeRate = $rate;
    }

    public function getNbpTableNo(): ?string
    {
        return $this->nbpTableNo;
    }

    public function setNbpTableNo(?string $tableNo): void
    {
        $this->nbpTableNo = $tableNo;
    }

    public function getEffectiveDate(): ?string
    {
        return $this->effectiveDate;
    }

    public function setEffectiveDate(?string $date): void
    {
        $this->effectiveDate = $date;
    }

    public function isBase(): bool
    {
        return $this->isBase;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function updateExchangeRate(float $rate, ?string $tableNo, ?string $effectiveDate): void
    {
        if ($this->isBase) {
            return;
        }
        $this->exchangeRate = $rate;
        $this->nbpTableNo = $tableNo;
        $this->effectiveDate = $effectiveDate;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'symbol' => $this->symbol,
            'exchange_rate' => $this->exchangeRate,
            'nbp_table_no' => $this->nbpTableNo,
            'effective_date' => $this->effectiveDate,
            'is_base' => $this->isBase ? 1 : 0,
            'is_active' => $this->isActive ? 1 : 0,
            'sort_order' => $this->sortOrder,
        ];
    }
}
