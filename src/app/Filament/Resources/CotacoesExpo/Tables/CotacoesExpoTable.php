<?php

namespace App\Filament\Resources\CotacoesExpo\Tables;

use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoContainer;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** cotacaoExpo/list (legado): as colunas e os filtros da lista, da cotação mais nova para a mais antiga. */
class CotacoesExpoTable
{
    private const PERIODS = ['hoje' => 'Hoje', 'semana' => 'Esta Semana', 'mes' => 'Este Mês'];

    /** getStatusIcon (legado): amarelo criada, verde associada a uma reserva, vermelho finalizada. */
    private const STATUS_COLORS = [CotacaoExpo::CREATED => 'warning', CotacaoExpo::ASSOCIATED => 'success', CotacaoExpo::FINISHED => 'danger'];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['cliente', 'armador', 'produto', 'portoOrigem', 'portoDestino', 'containers.equipment', 'items.equipment']))
            ->defaultSort('cotacao_expo_id', 'desc')
            ->columns([
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (CotacaoExpo $record) => $record->status_name)
                    ->color(fn (CotacaoExpo $record) => self::STATUS_COLORS[(int) $record->status] ?? 'warning'),
                TextColumn::make('cliente.nome')
                    ->label('Cliente')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('referencia')
                    ->label('Referência'),
                TextColumn::make('armador.nome')
                    ->label('Armador')
                    ->wrap(),
                TextColumn::make('produto.nome')
                    ->label('Produto')
                    ->wrap(),
                // getTipoContainer (legado): os equipamentos salvos; sem eles, os tipos usados nas despesas.
                TextColumn::make('equipamentos')
                    ->label('Equipamentos')
                    ->state(fn (CotacaoExpo $record) => ($record->containers->isNotEmpty()
                        ? $record->containers->map(fn (CotacaoExpoContainer $row) => $row->equipment?->nome)
                        : $record->items->map(fn ($item) => $item->equipment?->nome))
                        ->filter()
                        ->unique()
                        ->values()
                        ->all())
                    ->listWithLineBreaks(),
                TextColumn::make('portoOrigem.nome')
                    ->label('Origem')
                    ->wrap(),
                TextColumn::make('portoDestino.nome')
                    ->label('Destino')
                    ->wrap(),
                TextColumn::make('transbordo')
                    ->label('Transbordo')
                    ->wrap(),
                TextColumn::make('effective_date')
                    ->label('Effective Date')
                    ->date('d/m/Y'),
                TextColumn::make('validade')
                    ->label('Validade')
                    ->date('d/m/Y'),
            ])
            ->filters([
                SelectFilter::make('exibir')
                    ->label('Exibir')
                    ->options(self::PERIODS)
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'hoje' => $query->whereDate('created_at', today()),
                        'semana' => $query->whereDate('created_at', '>=', today()->startOfWeek()),
                        'mes' => $query->whereDate('created_at', '>=', today()->startOfMonth()),
                        default => $query,
                    }),
                // O legado procura pelo código da cotação: o primeiro número do texto digitado, com ou sem as letras da referência.
                Filter::make('referencia')
                    ->schema([TextInput::make('referencia')->label('Referência')])
                    ->query(fn (Builder $query, array $data) => preg_match('/\d+/', (string) ($data['referencia'] ?? ''), $found)
                        ? $query->where('cotacao_expo_id', (int) $found[0])
                        : $query),
                self::registerFilter('pessoa_id', 'Cliente', 'cliente', 'nome'),
                self::registerFilter('armador_id', 'Armador', 'armador', 'nome'),
                self::registerFilter('produto_id', 'Produto', 'produto', 'nome'),
                self::registerFilter('porto_origem_id', 'Porto Origem', 'portoOrigem', 'nome'),
                self::registerFilter('porto_destino_id', 'Porto Destino', 'portoDestino', 'nome'),
                // O legado junta o destino final (só acha cotação que tem um) e procura no endereço, país, estado e cidade.
                Filter::make('final_destination')
                    ->schema([TextInput::make('final_destination')->label('Final Destination')])
                    ->query(fn (Builder $query, array $data) => filled($data['final_destination'] ?? null)
                        ? $query->whereIn('destino_final_id', self::finalDestinations($data['final_destination']))
                        : $query),
                SelectFilter::make('created_by')
                    ->label('Autor')
                    ->options(fn () => self::authors()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(CotacaoExpo::STATUSES),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('created_at_de')->label('Cadastro de'),
                        DatePicker::make('created_at_ate')->label('Cadastro até'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['created_at_de'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '>=', "{$date} 00:00:00"))
                        ->when($data['created_at_ate'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '<=', "{$date} 23:59:59"))),
            ])
            ->recordUrl(fn (CotacaoExpo $record) => CotacaoExpoResource::getUrl('view', ['record' => $record]));
    }

    /**
     * getResponsaveisFechamentoChoices (legado): usuários da DMF com as credenciais fechamento e export.
     * Lê usuario e pessoa_usuario (pessoa 2, a DMF) em vez da view vw_usuarios_dmf, que é só essa junção e quebra quando o definer da view não existe no banco.
     */
    private static function authors(): array
    {
        return DB::table('usuario as u')
            ->join('pessoa_usuario as pu', 'pu.usuario_id', '=', 'u.usuario_id')
            ->where('pu.pessoa_id', 2)
            ->where('u.credentials', 'like', '%fechamento%')
            ->where('u.credentials', 'like', '%export%')
            ->orderBy('u.nome')
            ->pluck('u.nome', 'u.usuario_id')
            ->all();
    }

    /** @return list<int> */
    private static function finalDestinations(string $text): array
    {
        $like = "%{$text}%";

        return DB::table('destino_final as d')
            ->leftJoin('paises as p', 'p.paises_id', '=', 'd.pais_id')
            ->leftJoin('estados as e', 'e.estados_id', '=', 'd.estado_id')
            ->leftJoin('cidades as c', 'c.cidades_id', '=', 'd.cidade_id')
            ->where(fn ($q) => $q->where('d.endereco', 'like', $like)
                ->orWhere('p.nome', 'like', $like)
                ->orWhere('e.nome', 'like', $like)
                ->orWhere('c.nome', 'like', $like))
            ->pluck('d.destino_final_id')
            ->all();
    }

    /** Há cadastros sem nome, que não podem virar opção. */
    private static function registerFilter(string $column, string $label, string $relationship, string $title): SelectFilter
    {
        return SelectFilter::make($column)
            ->label($label)
            ->relationship($relationship, $title, fn (Builder $query) => $query->whereNotNull($title))
            ->searchable();
    }
}
