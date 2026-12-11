<?php

namespace Cobrancas\Core\Console;

use Cobrancas\Core\Enums\ChargeStatus;
use Cobrancas\Core\Models\Charge;
use Illuminate\Console\Command;
use Throwable;

class SyncCommand extends Command
{
    protected $signature = 'cobrancas:sync {--days=30 : Só cobranças criadas nos últimos N dias}';

    protected $description = 'Consulta o gateway e corrige o status de cobranças cujo webhook se perdeu (inclui pagas, para pegar estornos)';

    public function handle(): int
    {
        $changed = $failed = 0;

        Charge::query()
            ->whereIn('status', [ChargeStatus::Pending, ChargeStatus::Overdue, ChargeStatus::Paid])
            ->where('created_at', '>=', now()->subDays((int) $this->option('days')))
            ->each(function (Charge $charge) use (&$changed, &$failed) {
                try {
                    $changed += $charge->syncFromGateway() ? 1 : 0;
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("Cobrança {$charge->gateway_id}: {$e->getMessage()}");
                }
            });

        $this->info("Sincronização concluída: {$changed} atualizada(s), {$failed} falha(s).");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
