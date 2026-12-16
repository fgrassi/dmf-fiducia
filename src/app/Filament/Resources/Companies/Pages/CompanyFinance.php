<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\RelationManagers\BillingContactsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\BoletoTermsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\ChargeExceptionRelationManager;
use App\Filament\Resources\Companies\RelationManagers\FiduciaDiscountsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\NegotiatedRatesRelationManager;
use App\Filament\Resources\Companies\RelationManagers\NfseRulesRelationManager;
use BackedEnum;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** Os cadastros de cobrança do cliente (boleto, exceção, contatos, desconto, taxas e NFS-e) na ficha da empresa. */
class CompanyFinance extends ViewRecord
{
    protected static string $resource = CompanyResource::class;

    protected static ?string $title = 'Financeiro';

    protected static ?string $navigationLabel = 'Financeiro';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    /** A ficha pede `empresa`; os cadastros financeiros, `financial`, como nas telas gerais. */
    public static function canAccess(array $parameters = []): bool
    {
        return parent::canAccess($parameters) && (bool) auth()->user()?->hasLegacyCredential('financial');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getRelationManagersContentComponent()]);
    }

    public function getRelationManagers(): array
    {
        return [
            BoletoTermsRelationManager::class,
            ChargeExceptionRelationManager::class,
            BillingContactsRelationManager::class,
            FiduciaDiscountsRelationManager::class,
            NegotiatedRatesRelationManager::class,
            NfseRulesRelationManager::class,
        ];
    }
}
