<?php

namespace App\Console\Commands;

use App\Services\CustomerDirectoryService;
use Illuminate\Console\Command;

class BackfillCustomersCommand extends Command
{
    protected $signature = 'customers:backfill';

    protected $description = 'Genera y vincula fichas de clientes a partir de pedidos web y órdenes de Mercado Libre existentes';

    public function handle(CustomerDirectoryService $directoryService): int
    {
        $result = $directoryService->backfillFromExistingOrders();

        $this->table(
            ['Métrica', 'Cantidad'],
            [
                ['Pedidos Web vinculados', $result['web_linked']],
                ['Órdenes Mercado Libre vinculadas', $result['ml_linked']],
                ['Total de clientes en directorio', $result['customers_total']],
            ]
        );

        return self::SUCCESS;
    }
}
