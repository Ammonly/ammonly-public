<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsOrderKsefInvoiceRepositoryInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository for synchronized KSeF FA(3) invoice references and order KSeF backfill on the CMS tier.
 */
final readonly class SqlCmsOrderKsefInvoiceRepository implements CmsOrderKsefInvoiceRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /**
     * @return array{ksef_number: string, invoice_number: string}
     */
    public function findSyncedInvoiceMetadata(int $orderId): array
    {
        $invTable = CmsTierContext::tier($this->tablePrefix)->moduleTable('invoices');
        $columns = ($this->pdo !== null && $orderId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable)
            : [];
        if ($this->pdo === null || $columns === []) {
            return ['ksef_number' => '', 'invoice_number' => ''];
        }

        $hasInvNo = isset($columns['invoice_number']);
        $selectCols = $hasInvNo ? '`ksef_number`, `invoice_number`' : '`ksef_number`';
        $quotedInvoices = SqlIdentifierValidator::quote($invTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM {$quotedInvoices} "
            . 'WHERE `order_id` = :oid AND COALESCE(`special_access`, 1) = 1 ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':oid' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ksef_number' => '', 'invoice_number' => ''];
        }

        return [
            'ksef_number'    => trim((string) ($row['ksef_number'] ?? '')),
            'invoice_number' => trim((string) ($row['invoice_number'] ?? '')),
        ];
    }

    public function syncIssuedOrderKsefReference(int $orderId): string
    {
        $syncedKsef = $this->findSyncedInvoiceMetadata($orderId)['ksef_number'];
        if ($syncedKsef !== '' && $this->pdo !== null) {
            (new SqlCmsCheckoutLogisticsRepository($this->pdo, $this->tablePrefix))
                ->assignKsefReferenceNumberIfEmpty($orderId, $syncedKsef);
        }

        return $syncedKsef;
    }

    public function hasStorefrontSettingsTable(): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $settingsTable = CmsTierContext::tier($this->tablePrefix)->coreTable('settings_records');

        return SqlTableSchemaHelper::tableExists($this->pdo, $settingsTable);
    }
}
