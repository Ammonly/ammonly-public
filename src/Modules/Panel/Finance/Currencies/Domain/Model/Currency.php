<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Currency Domain Entity (`#87 Currencies`).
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
        private ?string $rateTableNo = null,
        private ?string $effectiveDate = null,
        private bool $isBase = false,
        private bool $isActive = true,
        private int $sortOrder = 10
    ) {
        $this->code = strtoupper(trim($code));
    }

    public static function createNew(
        string $code,
        string $name,
        string $symbol,
        float $exchangeRate,
        bool $isActive = true,
        int $sortOrder = 10
    ): self {
        $normalizedCode = strtoupper(trim($code));
        $normalizedSymbol = trim($symbol) !== '' ? trim($symbol) : $normalizedCode;

        return new self(
            null,
            $normalizedCode,
            trim($name),
            $normalizedSymbol,
            round(max(0.00000001, $exchangeRate), 8),
            null,
            date('Y-m-d'),
            false,
            $isActive,
            max(0, $sortOrder)
        );
    }

    public function applyMetadataUpdates(
        ?string $name,
        ?string $symbol,
        ?float $exchangeRate,
        ?bool $isActive,
        ?int $sortOrder
    ): void {
        if ($name !== null && trim($name) !== '') {
            $this->setName($name);
        }
        if ($symbol !== null && trim($symbol) !== '') {
            $this->setSymbol($symbol);
        }
        if ($exchangeRate !== null && !$this->isBase) {
            $this->setExchangeRate(round($exchangeRate, 8));
        }
        if ($isActive !== null) {
            $this->setIsActive($isActive);
        }
        if ($sortOrder !== null) {
            $this->setSortOrder($sortOrder);
        }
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

    public function setName(string $name): void
    {
        $this->name = trim($name);
    }

    public function getSymbol(): string
    {
        return $this->symbol;
    }

    public function setSymbol(string $symbol): void
    {
        $this->symbol = trim($symbol);
    }

    public function getExchangeRate(): float
    {
        return $this->exchangeRate;
    }

    public function setExchangeRate(float $rate): void
    {
        $this->exchangeRate = $rate;
    }

    public function getRateTableNo(): ?string
    {
        return $this->rateTableNo;
    }

    public function setRateTableNo(?string $tableNo): void
    {
        $this->rateTableNo = $tableNo;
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

    public function setIsBase(bool $isBase): void
    {
        $this->isBase = $isBase;
        if ($isBase) {
            $this->isActive = true;
            $this->exchangeRate = 1.0;
            $this->rateTableNo = 'BASE';
        }
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): void
    {
        if ($this->isBase && !$isActive) {
            return;
        }
        $this->isActive = $isActive;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): void
    {
        $this->sortOrder = max(0, $sortOrder);
    }

    public function updateExchangeRate(float $rate, ?string $tableNo, ?string $effectiveDate): void
    {
        if ($this->isBase) {
            return;
        }
        $this->exchangeRate = $rate;
        $this->rateTableNo = $tableNo;
        $this->effectiveDate = $effectiveDate;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'code'          => $this->code,
            'name'          => $this->name,
            'symbol'        => $this->symbol,
            'exchange_rate' => $this->exchangeRate,
            'rate_table_no' => $this->rateTableNo,
            'effective_date' => $this->effectiveDate,
            'is_base'       => $this->isBase ? 1 : 0,
            'is_active'     => $this->isActive ? 1 : 0,
            'sort_order'    => $this->sortOrder,
        ];
    }
}
