<?php

namespace Cobrancas\Filament\Support;

use Cobrancas\Core\Models\Charge;
use Cobrancas\Core\Models\Customer;
use Cobrancas\Core\Models\WebhookCall;
use Cobrancas\Filament\CobrancasPlugin;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Decide se o usuário atual pode usar uma tela ou ação do plugin.
 *
 * Ordem: policy do model (quando tem o método) → ->authorize() do plugin →
 * Gate::define('cobrancas.<ability>') → padrão do pacote.
 *
 * Padrão sem nenhuma configuração: tudo liberado, menos as abilities sensíveis
 * (editar, cancelar, estornar, configurações), que só ficam liberadas em ambiente local.
 */
class Authorization
{
    public const VIEW_ANY = 'viewAny';

    public const CREATE = 'create';

    public const EDIT = 'edit';

    public const CANCEL = 'cancel';

    public const REFUND = 'refund';

    public const REPROCESS_WEBHOOK = 'reprocessWebhook';

    public const SETTINGS = 'settings';

    /** Abilities negadas por padrão fora de ambiente local. */
    public const SENSITIVE = [self::EDIT, self::CANCEL, self::REFUND, self::SETTINGS];

    /** Model e método de policy que respondem por cada ability. */
    private const POLICY_METHODS = [
        self::VIEW_ANY => [null, 'viewAny'],
        self::CREATE => [Charge::class, 'create'],
        self::EDIT => [Charge::class, 'update'],
        self::CANCEL => [Charge::class, 'cancel'],
        self::REFUND => [Charge::class, 'refund'],
        self::REPROCESS_WEBHOOK => [WebhookCall::class, 'reprocess'],
    ];

    /**
     * @param  class-string<Model>|null  $model  para viewAny: o model da tela (Charge, Customer ou WebhookCall)
     */
    public static function allows(string $ability, ?Model $record = null, ?string $model = null): bool
    {
        $user = Filament::auth()->user();

        if ($user === null) {
            return false;
        }

        if (($policyAnswer = static::askPolicy($ability, $user, $record, $model)) !== null) {
            return $policyAnswer;
        }

        if ($callback = static::plugin()?->getAuthorizeUsing()) {
            return (bool) $callback($ability, $user, $record);
        }

        if (Gate::has("cobrancas.{$ability}")) {
            return Gate::forUser($user)->allows("cobrancas.{$ability}", $record ? [$record] : []);
        }

        return ! in_array($ability, self::SENSITIVE, true) || app()->isLocal();
    }

    private static function askPolicy(string $ability, $user, ?Model $record, ?string $model): ?bool
    {
        [$policyModel, $method] = self::POLICY_METHODS[$ability] ?? [null, null];
        if ($ability === self::CREATE) {
            $record = null; // o registro da linha é o pagador (qualquer model Billable); a policy é a de Charge
        }
        $policyModel = $record ? $record::class : ($model ?? $policyModel);

        if ($method === null || $policyModel === null || ! in_array($policyModel, [Charge::class, Customer::class, WebhookCall::class], true)) {
            return null;
        }

        $policy = Gate::getPolicyFor($policyModel);

        if ($policy === null || ! method_exists($policy, $method)) {
            return null;
        }

        return Gate::forUser($user)->allows($method, $record ?? $policyModel);
    }

    private static function plugin(): ?CobrancasPlugin
    {
        try {
            $plugin = Filament::getCurrentOrDefaultPanel()?->getPlugin('cobrancas');
        } catch (Throwable) {
            return null;
        }

        return $plugin instanceof CobrancasPlugin ? $plugin : null;
    }
}
