<?php

namespace App\Actions\Booking\Bls;

use App\Models\Embarque;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * api/drafts/create (legado): a intranet manda o draft que o cliente preencheu e ele vira uma linha de bl_online com seus
 * equipamentos (bl_online_equipments), que a aba Aprovação BL importa. Equipamento sem equipment_id é ignorado.
 * Diferente do legado, o draft e os equipamentos são gravados juntos: se um equipamento falha, nada fica pela metade.
 */
class ReceiveOnlineDraft
{
    private const DRAFT = [
        'draft_id' => 'draft_id', 'parent_draft_id' => 'parent_draft_id', 'version_number' => 'amend_number', 'shipper' => 'shipper',
        'port_trans' => 'port_trans', 'mark_nos' => 'mark_nos', 'num_pkgs' => 'num_pkgs', 'desc_pkgs' => 'desc_pkgs',
        'per_agreement' => 'per_agreement', 'instruction_type' => 'instruction_type', 'created_by' => 'created_by', 'send_at' => 'send_at',
    ];

    /** Colunas NOT NULL ou de texto: o legado grava '' (ou 0) quando o campo não vem. */
    private const DRAFT_DEFAULTS = [
        'shipper_tax_id' => ['shipper_tax_id', ''], 'consignee' => ['consignee', ''], 'consignee_tax_id' => ['consignee_tax_id', ''],
        'notify' => ['notify', ''], 'notify_tax_id' => ['notify_tax_id', ''], 'vessel' => ['vessel_voyage', ''],
        'place_delivery' => ['final_destination', ''], 'port_lading' => ['port_loading', ''], 'port_disc' => ['port_discharge', ''],
        'freight_at' => ['freight_at', ''], 'num_original' => ['num_original', 0], 'status' => ['status', 0], 'protocolo' => ['protocol', ''],
        'tipo_madeira' => ['wood_packing_type', 0], 'observacao' => ['observation', ''], 'also_notify' => ['also_notify', ''],
    ];

    private const EQUIPMENT = [
        'equipment_id', 'tare', 'container_number', 'seal_1', 'seal_2', 'seal_3', 'quantity', 'gross_weight', 'net_weight',
        'cubic_meters', 'vgm_number', 'vgm_weight', 'method',
    ];

    /** @param array<string, mixed> $data @return int o bl_online_id @throws DomainException */
    public function __invoke(array $data): int
    {
        if (empty($data['booking_id']) || empty($data['draft_id'])) {
            throw new DomainException('Missing required field: '.(empty($data['booking_id']) ? 'booking_id' : 'draft_id'));
        }

        if (! Embarque::whereKey($data['booking_id'])->exists()) {
            throw new DomainException('Booking not found');
        }

        $row = ['embarque_id' => $data['booking_id'], 'created_at' => now()->format('Y-m-d H:i:s')];

        foreach (self::DRAFT as $column => $key) {
            $row[$column] = $data[$key] ?? null;
        }

        foreach (self::DRAFT_DEFAULTS as $column => [$key, $default]) {
            $row[$column] = $data[$key] ?? $default;
        }

        return DB::transaction(function () use ($row, $data): int {
            $id = DB::table('bl_online')->insertGetId($row);

            foreach ((array) ($data['equipments'] ?? []) as $equipment) {
                if (! empty($equipment['equipment_id'])) {
                    DB::table('bl_online_equipments')->insert(['bl_id' => $id] + collect(self::EQUIPMENT)->mapWithKeys(fn (string $key) => [$key => $equipment[$key] ?? null])->all());
                }
            }

            return $id;
        });
    }
}
