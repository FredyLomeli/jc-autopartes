<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;
use Throwable;

class GenerateVapidKeysCommand extends Command
{
    protected $signature = 'push:generate-vapid-keys';

    protected $description = 'Genera un par de llaves VAPID (P-256) para Web Push y las muestra para copiarlas a .env.';

    public function handle(): int
    {
        try {
            $keys = VAPID::createVapidKeys();
        } catch (Throwable $e) {
            $this->error('No se pudieron generar las llaves VAPID: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Copia estas variables en tu archivo .env (no compartas la llave privada):');
        $this->newLine();
        $this->line('VAPID_SUBJECT="mailto:contacto@jc-autopartes-tepa.com"');
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->newLine();
        $this->comment('Después de guardarlas en .env ejecuta: php artisan optimize && php artisan queue:restart');

        return self::SUCCESS;
    }
}
