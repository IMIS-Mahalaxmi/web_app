<?php

namespace App\Services\EBPS;

use InvalidArgumentException;

class FlatBuildingPayload
{
    /** Reconstruct building fields expected by the existing EBPS importer. */
    public function fromRow(object $row): array
    {
        $id = trim((string) ($row->bldgprmt_tid ?? ''));
        if ($id === '') {
            throw new InvalidArgumentException('Missing bldgprmt_tid.');
        }
        $stage = strtolower(preg_replace('/[^a-z0-9]/i', '', $row->transaction_type ?? ''));
        $types = [
            'applicationforvacantland' => 'ApplicationForVacantLand',
            'vacantland' => 'ApplicationForVacantLand',
            'superstructure' => 'SuperStructure',
            'applicationforsuperstructure' => 'SuperStructure',
            'completion' => 'Completion',
            'applicationforcompletion' => 'Completion',
        ];
        if (!isset($types[$stage])) {
            throw new InvalidArgumentException('Unsupported or missing transaction_type: ' . ($row->transaction_type ?? '(null)'));
        }
        $type = $types[$stage];
        $payload = [
            'BldgPrmt_TID' => $id,
            'Bldgprmt_TID' => $id,
            'TransactionType' => $type === 'ApplicationForVacantLand' ? 'Application for Vacant Land' : $type,
        ];
        $fields = [
            'application_number' => 'ApplicationNumber',
            'ward' => 'Ward',
            'location' => 'ToleName',
            'tax_code' => 'tax_code',
            'floor_count' => 'NoOfStorey',
            'functional_use' => 'buildingPurposeNm',
            'structure_type' => 'structureType',
            'lat_designer' => 'Designer_Latitude',
            'long_designer' => 'Designer_Longitude',
            'ward_building_footprint' => 'Field_footprint',
            'designer_building_footprint' => 'Designer_footprint',
        ];
        foreach ($fields as $column => $key) {
            $value = $row->{$column} ?? null;
            if (is_array($value) || is_object($value)) {
                $value = json_encode($value, JSON_THROW_ON_ERROR);
            }
            $payload[$key] = $value === '' ? null : $value;
        }
        return [$type, $payload];
    }
}