<?php

namespace App\Http\Controllers\Api;
use Illuminate\Support\Facades\Cache;
use App\Jobs\ProcessEbpsInternalTablesJob;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;                 // CHANGED: ensure DB facade is imported
use Carbon\Carbon;
use App\Models\BuildingInfo\Building;             // CHANGED: Eloquent model must point to building_info.buildings
use App\Models\BuildingInfo\FunctionalUse;
use App\Models\BuildingInfo\StructureType;
use App\Models\BuildingInfo\UseCategory;          // CHANGED: used to map purpose name -> id
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;

class EbpsBuildingController extends Controller
{
    /**
     * Entry point called by your route:
     * /api/building-info/{ebps_id}/{transaction_type}
     */


    public function bulkStatus(string $jobId)
    {
        $status = Cache::get("bulkbuilding:status:$jobId", "processing");
        $result = Cache::get("bulkbuilding:result:$jobId");

        return response()->json([
            'success' => true,
            'status' => $status,
            'summary' => $result, // null until done/failed
        ]);
    }
    public function storeBulkBuilding(string $transaction_type, Request $request)
    {
        // accept both {records:[...]} or top-level [...]
        $records = $request->input('records');
        if (!is_array($records) || count($records) === 0) {
            $all = $request->all();
            if (is_array($all) && isset($all[0]) && is_array($all[0])) {
                $records = $all;
            }
        }

        if (!is_array($records) || count($records) === 0) {
            return response()->json([
                'success' => false,
                'message' => 'records must be a non-empty array'
            ], 422);
        }

        // ✅ safety: ensure runtime queue is correct (remove later)
        // Jobs are intentionally bypassed here; this endpoint stores rows now
        // and schedules the internal table updates after the response.

        $jobId = (string) Str::uuid();

        Cache::put("bulkbuilding:status:$jobId", "running", now()->addHours(6));

        $summary = ['inserted' => 0, 'failed' => 0, 'errors' => []];
        foreach ($records as $index => $row) {
            try {
                $rowRequest = Request::create('/', 'POST', $row);
                $response = $this->storeBuildingInfo($transaction_type, $rowRequest);
                $payload = method_exists($response, 'getData') ? $response->getData(true) : [];

                if (($payload['success'] ?? false) !== true) {
                    throw new \RuntimeException($payload['message'] ?? $payload['error_details'] ?? 'Row failed');
                }

                $summary['inserted']++;
            } catch (\Throwable $e) {
                $summary['failed']++;
                $summary['errors'][] = [
                    'index' => $index,
                    'ApplicationNumber' => $row['ApplicationNumber'] ?? null,
                    'BldgPrmt_TID' => $row['BldgPrmt_TID'] ?? $row['Bldgprmt_TID'] ?? $row['Bldgprmt_tid'] ?? null,
                    'error' => $e->getMessage(),
                ];
            }
        }

        Cache::put("bulkbuilding:result:$jobId", $summary, now()->addHours(6));
        Cache::put("bulkbuilding:status:$jobId", $summary['failed'] > 0 ? "failed" : "done", now()->addHours(6));

        return response()->json([
            'success' => true,
            'message' => 'Bulk import accepted',
            'job_id' => $jobId,
            'summary' => $summary
        ], 202);
    }

    public function storeBuildingInfo($transaction_type, Request $request)
    {
        $this->logIncomingEbpsPayload($transaction_type, $request);

        try {
            if ($transaction_type === 'ApplicationForVacantLand') {
                return $this->handleVacantLand($request);  // CHANGED: thin entry, delegates work
            } elseif ($transaction_type === 'SuperStructure') {
                return $this->handleSuperStructure($request); // TODO
            } elseif ($transaction_type === 'Completion') {
                return $this->handleBuildingComplition($request); // TODO
            }

            // Unsupported transaction
            return response()->json([
                'success' => false,
                'responseCode' => '400',
                'error_code' => 'INVALID_TRANSACTION_TYPE',
                'message' => "The transaction type '{$transaction_type}' is not supported."
            ], 400);

        } catch (\Throwable $e) {
            \Log::channel('ebps')->error('Failed in storeBuildingInfo method', [
                /* 'ebps_id'         => $ebps_id, */
                'transaction_type' => $transaction_type,
                'error' => $e->getMessage(),
                'timestamp' => Carbon::now()->toDateTimeString()
            ]);

            return response()->json([
                'success' => false,
                'responseCode' => '500',
                'error_code' => 'EXCEPTION',
                'message' => 'Internal Server Error',
                'error_details' => $e->getMessage(),
            ], 500);
        }
    }

    protected function logIncomingEbpsPayload(string $transactionType, Request $request): void
    {
        $logContext = [
            'transaction_type_path' => $transactionType,
            'ip' => $request->ip(),
            'timestamp' => Carbon::now()->toDateTimeString(),
        ];

        try {
            $now = Carbon::now();
            $rawBody = $request->getContent();
            $payload = $request->all();

            $directory = storage_path('logs/ebps/raw-json/' . $now->format('Y-m-d'));
            if (!is_dir($directory)) {
                @mkdir($directory, 0775, true);
            }

            $ebpsId = data_get($payload, 'BldgPrmt_TID')
                ?? data_get($payload, 'Bldgprmt_TID')
                ?? data_get($payload, 'Bldgprmt_tid')
                ?? 'unknown';

            $fileName = $now->format('His_u') . '_' . $transactionType . '_' . $ebpsId . '_' . Str::uuid() . '.json';
            $filePath = $directory . DIRECTORY_SEPARATOR . $fileName;

            $written = @file_put_contents(
                $filePath,
                $rawBody !== '' ? $rawBody : json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            );

            if ($written === false) {
                $filePath = null;
            }

            $this->writeEbpsLog('info', 'Incoming EBPS building payload', [
                'transaction_type_path' => $transactionType,
                'payload_file' => $filePath,
                'payload' => $payload,
                'raw_body' => $rawBody,
                'ip' => $request->ip(),
                'timestamp' => $now->toDateTimeString(),
            ]);
        } catch (\Throwable $e) {
            $this->writeEbpsLog('error', 'Failed to write incoming EBPS raw payload log', $logContext + [
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function writeEbpsLog(string $level, string $message, array $context = []): void
    {
        try {
            \Log::channel('ebps')->{$level}($message, $context);
        } catch (\Throwable $e) {
            try {
                \Log::{$level}($message, $context + ['ebps_log_error' => $e->getMessage()]);
            } catch (\Throwable $ignored) {
                error_log($message . ' ' . json_encode($context));
            }
        }
    }

    protected function handleVacantLand(Request $request)
    {
        $data = $this->normalizeEbpsPayload($request->all(), 'ApplicationForVacantLand');

        // 1) Minimal validation (only the fields we absolutely require) // NEW
        $validationError = $this->validateRequired($data, ['BldgPrmt_TID', 'TransactionType', 'Ward', 'ToleName']);
        /* dd($validationError); */
        if ($validationError) {
            return $validationError; // returns 422
        }
        $validationError = $this->validateIncomingPayload($data);
        if ($validationError) {
            return $validationError;
        }
        $this->upsertFlat($data);

        $this->processAfterResponse('ApplicationForVacantLand', $data);

        return $this->successResponse($data, 'ApplicationForVacantLand');
    }

    protected function normalizeEbpsPayload(array $data, string $transactionType): array
    {
        $aliases = [
            'BldgPrmt_TID' => ['Bldgprmt_TID', 'Bldgprmt_tid'],
            'Bldgprmt_TID' => ['BldgPrmt_TID', 'Bldgprmt_tid'],
            'buildingPurposeNm' => ['BuildingPurposeNm'],
            'structureType' => ['StructureType'],
            'Designer_Latitude' => ['DesignerLatitude'],
            'Designer_Longitude' => ['DesignerLongitude'],
            'contact_no' => ['ContactNo', 'Contact_No'],
            'gender' => ['Gender'],
            'Field_footprint' => ['FieldBldgFootPrint', 'Field_FootPrint'],
            'RodeCode' => ['Road_Code'],
            'SewerCode' => ['Sewer_Code'],
            'outletConnTo' => ['OutletConnTo'],
            'isLenWidDesign' => ['IsLenWidDesign'],
            'IsLenGretDesign' => ['IsLenWidDesign'],
            'IsWidGretDesign' => ['IsLenWidDesign'],
            'IsSepticTankSealed' => ['IsSepticSealed'],
            'septicLoc' => ['SepticLoc'],
            'SepticTankLocationSanitation' => ['SepticLoc'],
            'OutletPipeConnectSanitaion' => ['OutletConnTo'],
            'OutletPipeConectionDesigner' => ['OutletConnTo'],
            'inspectedDate' => ['InspectedDate'],
            'citizenshipNum' => ['CitizenshipNo', 'CitizenshipNum'],
        ];

        foreach ($aliases as $target => $sources) {
            if (!array_key_exists($target, $data) || $data[$target] === null || $data[$target] === '') {
                foreach ($sources as $source) {
                    if (array_key_exists($source, $data) && $data[$source] !== null && $data[$source] !== '') {
                        $data[$target] = $data[$source];
                        break;
                    }
                }
            }
        }

        $ebpsId = $data['BldgPrmt_TID'] ?? $data['Bldgprmt_TID'] ?? $data['Bldgprmt_tid'] ?? null;
        if ($ebpsId !== null && $ebpsId !== '') {
            $data['BldgPrmt_TID'] = $ebpsId;
            $data['Bldgprmt_TID'] = $ebpsId;
        }

        $data['TransactionType'] = $data['TransactionType'] ?? $transactionType;
        $data['TransactionType_Nm'] = $data['TransactionType_Nm'] ?? $data['TransactionType'];

        return $data;
    }

    protected function nullIfBlank($value)
    {
        return $value === '' ? null : $value;
    }

    protected function nullableInt($value): ?int
    {
        $value = $this->nullIfBlank($value);

        return $value === null ? null : (int) $value;
    }

    protected function processAfterResponse(string $transactionType, array $data): void
    {
        ProcessEbpsInternalTablesJob::dispatch($transactionType, $data)
            ->onConnection('database')
            ->onQueue('ebps');
    }

    protected function successResponse(array $data, string $transactionType)
    {
        return response()->json([
            'success' => true,
            'responseCode' => '200',
            'content' => 'OK',
            'message' => 'EBPS building data saved successfully.',
            'transaction_type' => $transactionType,
            'received_data' => [
                'BldgPrmt_TID' => data_get($data, 'BldgPrmt_TID') ?? data_get($data, 'Bldgprmt_TID'),
                'ApplicationNumber' => data_get($data, 'ApplicationNumber'),
                'Ward' => data_get($data, 'Ward'),
                'TransactionType' => data_get($data, 'TransactionType'),
                'HouseOwnerNm' => data_get($data, 'HouseOwnerNm'),
                'timestamp' => Carbon::now()->toDateTimeString(),
            ],
        ], 200);
    }

    /** Import only a building, without owners, containments or photos. */
    public function syncBuildingFromEbps(string $transactionType, array $data): Building
    {
        switch ($transactionType) {
            case 'ApplicationForVacantLand':
                return $this->upsertBuildingFromEbps($data);
            case 'SuperStructure':
                return $this->upseertSSBuildingFromEBPS($data);
            case 'Completion':
                return $this->upsertCompletionBuildingFromEBPS($data);
            default:
                throw new \InvalidArgumentException("Unsupported EBPS transaction type: {$transactionType}");
        }
    }

    public function processInternalTables(string $transactionType, array $data): void
    {
        DB::beginTransaction();
        try {
            if ($transactionType === 'ApplicationForVacantLand') {
                $building = $this->upsertBuildingFromEbps($data);
                $this->upsertOwnerFromEbps($building->bin, $data);
                $this->createContainmentAndLink($building->bin, $data);
            } elseif ($transactionType === 'SuperStructure') {
                $building = $this->upseertSSBuildingFromEBPS($data);
                $this->upsertOwnerFromSS($building->bin, $data);
                $this->upsertSSContainmentFromEBPS($building->bin, $data);
                $this->createSSContainmentInspectionAndQuestions($data);
            } elseif ($transactionType === 'Completion') {
                $building = $this->upsertCompletionBuildingFromEBPS($data);
                $this->saveCompletionImagesByBin($building->bin, $data['Photos'] ?? []);
                $this->upsertCompletionOwnerFromEBPS($building->bin, $data);
                $this->upsertCompletionContainmentFromEBPS($building->bin, $data);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    // NEW: inserts the incoming payload into the flat table (lowercase schema/table)
    protected function insertIntoFlat(array $data): void
    {
        DB::table('ebps_flat_table.ebps_building_info')->updateOrInsert(
            [
                'bldgprmt_tid' => $data['Bldgprmt_TID'] ?? null,
            ],
            [
                'bldgprmt_tid' => data_get($data, 'BldgPrmt_TID'),
                'application_number' => data_get($data, 'ApplicationNumber'),
                'tax_code' => data_get($data, 'tax_code'),
                'structure_type' => $this->resolveEbpsStructureTypeName(data_get($data, 'structureType')),
                'ward' => data_get($data, 'Ward'),
                'transaction_type' => data_get($data, 'TransactionType'),
                'lat_designer' => data_get($data, 'Designer_Latitude'),
                'long_designer' => data_get($data, 'Designer_Longitude'),
                'functional_use' => $this->resolveEbpsFunctionalUseName(data_get($data, 'buildingPurposeNm')),
                'owner' => data_get($data, 'HouseOwnerNm'),
                'floor_count' => $this->nullableInt(data_get($data, 'NoOfStorey')),
                'location' => data_get($data, 'ToleName'),
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]
        );
    }
    protected function upsertFlat(array $data): void
    {
        DB::table('ebps_flat_table.ebps_building_info')->updateOrInsert(
            [
                'bldgprmt_tid' => data_get($data, 'BldgPrmt_TID'),
            ],
            [
                'application_number' => data_get($data, 'ApplicationNumber'),
                'transaction_type' => data_get($data, 'TransactionType'),
                'tax_code' => data_get($data, 'tax_code'),
                'structure_type' => $this->resolveEbpsStructureTypeName(data_get($data, 'structureType')),
                'ward' => data_get($data, 'Ward'),
                'road_code' => data_get($data, 'RodeCode'),
                'sewer_code' => data_get($data, 'SewerCode'),
                'lat_designer' => data_get($data, 'Designer_Latitude'),
                'long_designer' => data_get($data, 'Designer_Longitude'),
                'lat_ward' => data_get($data, 'Field_Latitude'),
                'long_ward' => data_get($data, 'Field_Longitude'),
                'functional_use' => $this->resolveEbpsFunctionalUseName(data_get($data, 'buildingPurposeNm')),
                'owner' => data_get($data, 'HouseOwnerNm'),
                'floor_count' => $this->nullableInt(data_get($data, 'NoOfStorey')),
                'location' => data_get($data, 'ToleName'),
                'length' => data_get($data, 'SepticTankLength'),
                'width' => data_get($data, 'SepticTankWidth'),
                'depth' => data_get($data, 'SepticTankDepth'),
                'ward_building_footprint' => data_get($data, 'Field_footprint'),
                'designer_building_footprint' => data_get($data, 'Designer_footprint'),
                'gender' => data_get($data, 'gender'),
                'contact_no' => data_get($data, 'contact_no'),
                'citizenship_number' => data_get($data, 'citizenshipNum'),
                'first_chamber_length' => data_get($data, 'FirstChamberLength'),
                'septic_tank_location' => data_get($data, 'SepticTankLocation'),
                'septic_outlet_pipe' => data_get($data, 'SepticOutletpipe'),
                'no_of_users' => data_get($data, 'NoOfUser'),
                'map_sheet' => data_get($data, 'MapSheet'),
                'land_parcel' => data_get($data, 'LandPrcl'),
                'land_area_sq_ft' => data_get($data, 'LandAreaSqFt'),
                'land_area_sq_m' => data_get($data, 'LandAreaSqM'),
                'issepticsealed' => data_get($data, 'IsSepticSealed'),
                'issepticcompartments' => data_get($data, 'IsSepticCompartments'),
                'isseptictankdepth' => data_get($data, 'IsSepticTankDepth'),
                'islengretdesign' => data_get($data, 'IsLenGretDesign') ?? data_get($data, 'isLenWidDesign'),
                'iswidgretdesign' => data_get($data, 'IsWidGretDesign') ?? data_get($data, 'isLenWidDesign'),
                'islensepticdouble' => data_get($data, 'IsLenSepticDouble'),
                'islenwiddesign' => data_get($data, 'isLenWidDesign'),
                'ischamberlength' => data_get($data, 'IsChamberLength'),
                'ispipeinoutletlevel' => data_get($data, 'IsPipeInOutletLevel'),
                'ispartwalldepth' => data_get($data, 'IsPartWallDepth'),
                'isinnoutletsection' => data_get($data, 'IsInNOutLetSection'),
                'outlet_conn_to' => data_get($data, 'outletConnTo'),
                'septic_loc' => data_get($data, 'septicLoc'),
                'inspecteddate' => data_get($data, 'inspectedDate'),
                'bldg_approve_date' => data_get($data, 'BldgApproveDate'),
                'submitted_at' => data_get($data, 'BldgApproveDate'),
                'updated_at' => Carbon::now(),
                'created_at' => Carbon::now(),
            ]
        );
    }
    // NEW: upserts a row in building_info.buildings using EBPS payload
    protected function upsertBuildingFromEbps(array $data): Building
    {
        $ebpsId = (string) data_get($data, 'BldgPrmt_TID');
        $ward = data_get($data, 'Ward');
        $locality = data_get($data, 'ToleName');
        $taxCode = data_get($data, 'tax_code');
        $floors = $this->nullableInt(data_get($data, 'NoOfStorey'));

        $transactionType = (string) data_get($data, 'TransactionType'); // e.g. "Application for Vacant Land"
        $constructionStatus = null;

        if (!empty($transactionType)) {
            // strips the leading "Application for "
            $constructionStatus = Str::replaceFirst('Application for ', '', $transactionType);
            // For "Application for Vacant Land" -> "Vacant Land"
        }

        $functionalUseId = $this->resolveEbpsFunctionalUseId(data_get($data, 'buildingPurposeNm'));
        $structureTypeId = $this->resolveEbpsStructureTypeId(data_get($data, 'structureType'));

        // Map "Residential" -> use_category_id (case-insensitive)               // CHANGED
        $useCategoryName = (string) data_get($data, 'buildingPurposeNm');
        $useCategoryId = $this->resolveUseCategoryIdByName($useCategoryName);  // NEW

        // Convert lon/lat point to a small MultiPolygon (0.5 m buffer)          // CHANGED
        $lon = is_null(data_get($data, 'Designer_Longitude')) ? null : (float) data_get($data, 'Designer_Longitude');
        $lat = is_null(data_get($data, 'Designer_Latitude')) ? null : (float) data_get($data, 'Designer_Latitude');
        $geomExpr = $this->buildMultiPolygonFromPoint($lon, $lat);               // NEW (returns DB::raw(...) or null)

        // Fetch by ebps_id or create new
        $building = Building::withTrashed()->where('ebps_id', $ebpsId)->first();
        if (!$building) {
            $building = new Building();
            $building->bin = $this->nextBuildingBin();
        } elseif ($building->trashed()) {
            $building->restore();
        }

        $building->ebps_id = $ebpsId;
        $building->ward = $ward;
        $building->house_locality = $locality;
        $building->tax_code = $taxCode;
        $building->floor_count = $floors;
        $building->construction_status = $constructionStatus;

        if ($functionalUseId) {
            $building->functional_use_id = $functionalUseId;
        }
        if ($structureTypeId) {
            $building->structure_type_id = $structureTypeId;
        }
        if ($useCategoryId) {
            $building->use_category_id = $useCategoryId;
        }
        if ($geomExpr) {
            $building->geom = $geomExpr;  // geometry(MultiPolygon,4326) column
        }

        $building->save();

        return $building;
    }

    // NEW: resolve use_category id from its name (case-insensitive)
    protected function resolveUseCategoryIdByName(?string $name): ?int
    {
        if (!$name)
            return null;

        return UseCategory::query()
            ->whereRaw('LOWER(name) = LOWER(?)', [$name])
            ->value('id');
    }

    protected function resolveEbpsFunctionalUseName(?string $buildingPurposeName): ?string
    {
        $candidates = $this->ebpsFunctionalUseCandidates($buildingPurposeName);

        foreach ($candidates as $candidate) {
            $exists = FunctionalUse::query()
                ->whereRaw('LOWER(name) = LOWER(?)', [$candidate])
                ->exists();

            if ($exists) {
                return $candidate;
            }
        }

        return $candidates[0] ?? null;
    }

    protected function resolveEbpsFunctionalUseId(?string $buildingPurposeName): ?int
    {
        foreach ($this->ebpsFunctionalUseCandidates($buildingPurposeName) as $candidate) {
            $id = FunctionalUse::query()
                ->whereRaw('LOWER(name) = LOWER(?)', [$candidate])
                ->value('id');

            if ($id) {
                return $id;
            }
        }

        return null;
    }

    protected function ebpsFunctionalUseCandidates(?string $buildingPurposeName): array
    {
        if (!$buildingPurposeName) {
            return [];
        }

        $normalized = (string) Str::of($buildingPurposeName)
            ->lower()
            ->replaceMatches('/\s+/', ' ')
            ->trim();

        $map = [
            'commercial and residential' => [
                'Mixed',
                'Mixed (Residential, Commercial, Office uses)',
            ],

            'residential' => [
                'Residential',
            ],

            'commercial' => [
                'Commercial',
            ],

            'apartment' => [
                'Residential',
            ],

            'hotel' => [
                'Commercial',
            ],

            'institutional/organization' => [
                'Recreational Institution',
                'Social Institution',
                'Cultural and Religious',
                'Financial Institution',
            ],

            'school/college' => [
                'Educational',
            ],

            'university' => [
                'Educational',
            ],

            'government or semi government' => [
                'Public Institution',
                'Government Institution',
            ],

            'hospital/nursing home' => [
                'Health Institution',
            ],

            'industry' => [
                'Industrial',
            ],
        ];

        return $map[$normalized] ?? [trim($buildingPurposeName)];
    }

    protected function resolveEbpsStructureTypeName(?string $sourceStructureType): ?string
    {
        $candidates = $this->ebpsStructureTypeCandidates($sourceStructureType);

        foreach ($candidates as $candidate) {
            $exists = StructureType::query()
                ->whereRaw('LOWER(type) = LOWER(?)', [$candidate])
                ->exists();

            if ($exists) {
                return $candidate;
            }
        }

        return $candidates[0] ?? null;
    }

    protected function resolveEbpsStructureTypeId(?string $sourceStructureType): ?int
    {
        foreach ($this->ebpsStructureTypeCandidates($sourceStructureType) as $candidate) {
            $id = StructureType::query()
                ->whereRaw('LOWER(type) = LOWER(?)', [$candidate])
                ->value('id');

            if ($id) {
                return $id;
            }
        }

        return null;
    }

    protected function ebpsStructureTypeCandidates(?string $sourceStructureType): array
    {
        if (!$sourceStructureType) {
            return [];
        }

        $normalized = (string) Str::of($sourceStructureType)
            ->lower()
            ->replaceMatches('/\s+/', ' ')
            ->trim();

        $map = [
            'rcc frame structure' => ['RCC Framed', 'RCC framed'],
            'rcc framed structure' => ['RCC Framed', 'RCC framed'],
            'rcc framed' => ['RCC Framed', 'RCC framed'],
            'load bearing' => [
                'Load Bearing with Cement Mortar',
                'Load Bearing with Mud-Lime Mortar',
                'Load bearing',
            ],
            'steel' => ['Steel Structure'],
            'steel structure' => ['Steel Structure'],
        ];

        return $map[$normalized] ?? [trim($sourceStructureType)];
    }

    // NEW: build a tiny MultiPolygon from lon/lat point; returns DB::raw(...) or null
    protected function buildMultiPolygonFromPoint(?float $lon, ?float $lat)
    {
        if (is_null($lon) || is_null($lat)) {
            return null;
        }

        // Buffer as geography to use meters, cast back to geometry, then ST_Multi to ensure MultiPolygon
        return DB::raw(sprintf(
            "ST_Multi((ST_Buffer(ST_SetSRID(ST_Point(%F,%F),4326)::geography, 0.5))::geometry)",
            $lon,
            $lat
        ));
    }

    private function nextBuildingBin(): string
    {
        $next = DB::table(DB::raw('building_info.buildings'))
            ->selectRaw("COALESCE(MAX(NULLIF(REGEXP_REPLACE(bin,'\\D','','g'),'')::int),0) + 1 AS n")
            ->value('n');

        do {
            $bin = 'B' . $next;
            $exists = DB::table('building_info.buildings')
                ->whereRaw('LOWER(bin) = LOWER(?)', [$bin])
                ->exists();
            $next++;
        } while ($exists);

        return $bin;
    }

    // NEW: upsert owner in building_info.owners using same BIN as building
    protected function upsertOwnerFromEbps(string $bin, array $data): void
    {

        $rawOwner = data_get($data, 'HouseOwnerNm');
        $rawGender = data_get($data, 'gender');
        $rawPhone = data_get($data, 'contact_no');
        $rawNid = data_get($data, 'citizenshipNum');

        if (is_array($rawOwner)) {
            $ownerName = implode(', ', array_filter($rawOwner));
        } else {
            $parts = array_map('trim', explode(',', (string) $rawOwner));
            $ownerName = implode(', ', array_filter($parts));
        }
        $normalize = function ($value) {
            if (is_array($value)) {
                return implode(', ', array_filter($value));
            }

            $parts = array_map('trim', explode(',', (string) $value));
            return implode(', ', array_filter($parts));
        };
        $ownerName = data_get($data, 'HouseOwnerNm');
        $ownerGender = $normalize($rawGender);
        $ownerPhone = $normalize($rawPhone);
        $nid = $normalize($rawNid);

        // If there’s an owners model, use it; otherwise, raw table insert/update
        // Here we use raw table to avoid guessing your Eloquent model name.
        $now = Carbon::now();

        // Try update-first; if not exists, insert
        $exists = DB::table('building_info.owners')                         // NOTE: ensure this table exists
            ->where('bin', $bin)
            ->whereNull('deleted_at')                                      // NOTE: if soft-deletes
            ->exists();

        if ($exists) {
            DB::table('building_info.owners')->where('bin', $bin)->update([ // CHANGED
                'owner_name' => $ownerName,
                'owner_gender' => $ownerGender,
                'owner_contact' => $ownerPhone,
                'nid' => $nid,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('building_info.owners')->insert([                    // NEW
                'bin' => $bin,
                'owner_name' => $ownerName,
                'owner_gender' => $ownerGender,
                'owner_contact' => $ownerPhone,
                'nid' => $nid,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function mapContainmentLocation(?string $location): ?string
    {
        if (!$location) {
            return null;
        }

        $location = trim(strtolower($location));

        // Any value containing "inside"
        if (str_contains($location, 'inside')) {
            return 'Inside the house';
        }

        // Any value containing "outside"
        if (str_contains($location, 'outside')) {
            return 'Outside the house';
        }

        // Default fallback (optional)
        return null;
    }

    private function mapOutletPipeToContainmentTypeLabel(?string $outlet): ?string
    {
        $v = strtolower(trim((string) $outlet));

        if ($v === '')
            return null;

        // normalize common variants
        $v = str_replace(['sewer network', 'sewer'], 'sewer network', $v);
        $v = str_replace(['soakpit', 'soak-pit'], 'soak pit', $v);

        return match (true) {
            str_contains($v, 'sewer network') => 'Septic Tank connected to Sewer Network',
            str_contains($v, 'soak pit') => 'Septic Tank connected to Soak Pit',
            $v === 'none' || str_contains($v, 'without') || str_contains($v, 'no outlet')
            => 'Septic Tank without Outlet Connection',
            default => null, // unknown -> leave null (or choose "Unknown Outlet Connection")
        };
    }
    private function getContainmentTypeIdByLabel(?string $label): ?int
    {
        if (!$label)
            return null;

        return DB::table('fsm.containment_types')
            ->where('type', $label)
            ->value('id');
    }

    private function createContainmentAndLink(string $bin, array $data): ?string
    {
        // Skip if no septic fields present
        if (
            is_null(data_get($data, 'SepticTankLength')) &&
            is_null(data_get($data, 'SepticTankWidth')) &&
            is_null(data_get($data, 'SepticTankDepth')) &&
            is_null(data_get($data, 'SepticTankLocation'))
        ) {
            return null;
        }

        $mappedLocation = $this->mapContainmentLocation(data_get($data, 'SepticTankLocation'));
        $outletLabel = $this->mapOutletPipeToContainmentTypeLabel(data_get($data, 'SepticOutletpipe'));
        $typeId = $this->getContainmentTypeIdByLabel($outletLabel);
        $now = now();

        // 🔹 Check if this BIN already has a containment link
        $existingLink = DB::table('building_info.build_contains')
            ->where('bin', $bin)
            ->first();

        if ($existingLink) {
            // 🔹 Update existing containment
            $containmentId = $existingLink->containment_id;

            DB::table('fsm.containments')
                ->where('id', $containmentId)
                ->update([
                    'type_id' => $typeId,
                    'location' => $mappedLocation,
                    'tank_length' => data_get($data, 'SepticTankLength'),
                    'tank_width' => data_get($data, 'SepticTankWidth'),
                    'depth' => data_get($data, 'SepticTankDepth'),
                    'updated_at' => $now,
                ]);

            return $containmentId;
        }

        // 🔹 If no existing link: create new containment + pivot
        $containmentId = $this->nextContainmentId();

        DB::table('fsm.containments')->insert([
            'id' => $containmentId,
            'type_id' => $typeId,
            'location' => $mappedLocation,
            'tank_length' => data_get($data, 'SepticTankLength'),
            'tank_width' => data_get($data, 'SepticTankWidth'),
            'depth' => data_get($data, 'SepticTankDepth'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('building_info.build_contains')->insert([
            'bin' => $bin,
            'containment_id' => $containmentId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $containmentId;
    }

    private function nextContainmentId(): string
    {
        $next = DB::table(DB::raw('fsm.containments'))
            ->selectRaw("COALESCE(MAX(REGEXP_REPLACE(id,'\\D','','g')::int),0) + 1 AS n")
            ->value('n');

        return 'C' . str_pad($next, 6, '0', STR_PAD_LEFT);
    }

    // NEW: tiny validator for required keys; returns JSON 422 or null
    protected function validateRequired(array $data, array $requiredKeys)
    {
        $missing = [];
        foreach ($requiredKeys as $key) {
            if (data_get($data, $key) === null || data_get($data, $key) === '') {
                $missing[] = $key;
            }
        }
        if (!empty($missing)) {
            return response()->json([
                'success' => false,
                'responseCode' => '422',
                'error_code' => 'VALIDATION_ERROR',
                'error_details' => 'Missing required fields: ' . implode(', ', $missing)
            ], 422);
        }
        return null;
    }

    protected function validateIncomingPayload(array $data)
    {
        $errors = [];

        foreach ($data as $key => $value) {
            if ($this->containsTemplatePlaceholder($value)) {
                $errors[$key][] = 'Template placeholder values are not allowed.';
            }
        }

        $numericFields = [
            'BldgPrmt_TID',
            'Bldgprmt_TID',
            'Bldgprmt_tid',
            'NoOfStorey',
            'LandAreaSqFt',
            'LandAreaSqM',
            'NoOfUser',
            'SepticTankLength',
            'SepticTankDepth',
            'SepticTankWidth',
            'FirstChamberLength',
            'Designer_Latitude',
            'Designer_Longitude',
            'Field_Latitude',
            'Field_Longitude',
        ];

        foreach ($numericFields as $field) {
            $value = data_get($data, $field);
            if ($value === null || $value === '') {
                continue;
            }

            if (!is_numeric(trim((string) $value))) {
                $errors[$field][] = 'Must be numeric.';
            }
        }

        foreach (['BldgPrmt_TID', 'Bldgprmt_TID', 'Bldgprmt_tid'] as $field) {
            $value = data_get($data, $field);
            if ($value !== null && $value !== '' && !preg_match('/^\d+$/', trim((string) $value))) {
                $errors[$field][] = 'Must contain digits only.';
            }
        }

        foreach (['ApplicationNumber', 'tax_code'] as $field) {
            $value = data_get($data, $field);
            if (is_string($value) && preg_match('/\{\{.*?\}\}/', $value)) {
                $errors[$field][] = 'Must not contain placeholders.';
            }
        }

        if (!empty($errors)) {
            return response()->json([
                'success' => false,
                'responseCode' => '422',
                'error_code' => 'VALIDATION_ERROR',
                'message' => 'Invalid EBPS payload. Flat table was not updated.',
                'errors' => $errors,
            ], 422);
        }

        return null;
    }

    protected function containsTemplatePlaceholder($value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsTemplatePlaceholder($item)) {
                    return true;
                }
            }

            return false;
        }

        return is_string($value) && preg_match('/\{\{.*?\}\}/', $value) === 1;
    }

    // Super Structuture.
    protected function handleSuperStructure(Request $request)
    {
        try {
            $data = $this->normalizeEbpsPayload($request->all(), 'SuperStructure');

            $buildingPermitId = data_get($data, 'Bldgprmt_TID')
                ?? data_get($data, 'BldgPrmt_TID');

            // Add buildingPermitId into data if needed
            $data['Bldgprmt_TID'] = $buildingPermitId;

            $validationError = $this->validateRequired($data, ['Bldgprmt_TID']);
            if ($validationError) {
                return $validationError;
            }
            $validationError = $this->validateIncomingPayload($data);
            if ($validationError) {
                return $validationError;
            }

            $this->insertSSdataInFlatTable($data);

            $this->processAfterResponse('SuperStructure', $data);

            return $this->successResponse($data, 'SuperStructure');

        } catch (\Throwable $e) {
            \Log::channel('ebps')->error('Failed inserting SS flat table data', [
                'ebps_id' => $buildingPermitId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'responseCode' => '500',
                'error_code' => 'EXCEPTION',
                'message' => 'Failed to insert Super Structure data',
                'error_details' => $e->getMessage(),
            ], 500);
        }
    }

    protected function insertSSdataInFlatTable(array $data)
    {
        DB::table('ebps_flat_table.ebps_building_info')->updateOrInsert(
            [
                'bldgprmt_tid' => $data['Bldgprmt_TID'] ?? null,
            ],
            [
                'bldgprmt_tid' => $data['Bldgprmt_TID'] ?? null,
                'transaction_type' => $data['TransactionType_Nm'] ?? null,
                'road_code' => $data['RodeCode'] ?? null,
                'application_number' => $data['ApplicationNumber'] ?? null,
                'structure_type' => $this->resolveEbpsStructureTypeName(data_get($data, 'structureType')),
                'sewer_code' => $data['SewerCode'] ?? null,
                'ward' => data_get($data, 'Ward'),
                'location' => data_get($data, 'ToleName'),
                'map_sheet' => data_get($data, 'MapSheet'),
                'land_parcel' => data_get($data, 'LandPrcl'),
                'land_area_sq_ft' => data_get($data, 'LandAreaSqFt'),
                'land_area_sq_m' => data_get($data, 'LandAreaSqM'),

                // septic outlet info
                'outlet_pipe_connect_designer' => $data['OutletPipeConectionDesigner'] ?? null,
                'outlet_pipe_connect_sanitation' => $data['OutletPipeConnectSanitaion'] ?? null,

                // septic dimensions (numeric(10,2))
                'length' => isset($data['SepticTankLength']) ? (float) $data['SepticTankLength'] : null,
                'width' => isset($data['SepticTankWidth']) ? (float) $data['SepticTankWidth'] : null,
                'depth' => isset($data['SepticTankDepth']) ? (float) $data['SepticTankDepth'] : null,

                // date (Postgres will accept null or proper date)
                'construction_date' => $data['Construction_Date'] ?? null,

                // functional use
                'functional_use' => $this->resolveEbpsFunctionalUseName(data_get($data, 'buildingPurposeNm')),

                // designer location (numeric(10,6) in DB)
                'lat_designer' => isset($data['Designer_Latitude'])
                    ? (float) trim($data['Designer_Latitude'])
                    : null,
                'long_designer' => isset($data['Designer_Longitude'])
                    ? (float) trim($data['Designer_Longitude'])
                    : null,

                // footprints (jsonb) – Laravel will send as text; Postgres will cast if it's valid JSON
                'lat_ward' => data_get($data, 'Field_Latitude'),
                'long_ward' => data_get($data, 'Field_Longitude'),
                'ward_building_footprint' => $data['Field_footprint'] ?? null,
                'designer_building_footprint' => $data['Designer_footprint'] ?? null,

                // owner/contact
                'owner' => $data['HouseOwnerNm'] ?? null,
                'gender' => isset($data['gender']) ? trim($data['gender']) : null,
                'contact_no' => $data['contact_no'] ?? null,
                'citizenship_number' => data_get($data, 'citizenshipNum'),
                'floor_count' => $this->nullableInt(data_get($data, 'NoOfStorey')),
                'first_chamber_length' => data_get($data, 'FirstChamberLength'),
                'septic_tank_location' => data_get($data, 'SepticTankLocation'),
                'septic_outlet_pipe' => data_get($data, 'SepticOutletpipe'),
                'no_of_users' => data_get($data, 'NoOfUser'),

                // septic design flags (booleans)
                'issepticsealed' => $data['IsSepticSealed'] ?? null,
                'issepticcompartments' => $data['IsSepticCompartments'] ?? null,
                'isseptictankdepth' => $data['IsSepticTankDepth'] ?? null,
                'islengretdesign' => $data['IsLenGretDesign'] ?? data_get($data, 'isLenWidDesign'),
                'iswidgretdesign' => $data['IsWidGretDesign'] ?? data_get($data, 'isLenWidDesign'),
                'islensepticdouble' => $data['IsLenSepticDouble'] ?? null,
                'islenwiddesign' => data_get($data, 'isLenWidDesign'),
                'ischamberlength' => $data['IsChamberLength'] ?? null,
                'ispipeinoutletlevel' => $data['IsPipeInOutletLevel'] ?? null,
                'ispartwalldepth' => $data['IsPartWallDepth'] ?? null,
                'isinnoutletsection' => $data['IsInNOutLetSection'] ?? null,
                'isseptictanksealed' => $data['IsSepticTankSealed'] ?? null,
                'isinletnoutletsection' => $data['IsInletNOutletSection'] ?? null,
                'outlet_conn_to' => data_get($data, 'outletConnTo'),
                'septic_loc' => data_get($data, 'septicLoc'),

                // inspection date
                'inspecteddate' => $data['inspectedDate'] ?? null,
                'bldg_approve_date' => data_get($data, 'BldgApproveDate'),
                'submitted_at' => data_get($data, 'BldgApproveDate'),

                // timestamps
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    protected function upseertSSBuildingFromEBPS(array $data)
    {

        $ebpsId = (string) (
            data_get($data, 'Bldgprmt_TID') ??
            data_get($data, 'BldgPrmt_TID')
        );

        if ($ebpsId === '') {
            throw new \InvalidArgumentException('Bldgprmt_TID (EBPS ID) is required for Super Structure.');
        }
        $constructionStatus = 'Super Structure';


        $building = Building::withTrashed()->where('ebps_id', $ebpsId)->first();
        // ---------------- CASE 1: Not found → create new building + BIN ----------------
        if (!$building) {
            $building = new Building();

            // Generate next BIN (e.g. B000123 → B000124)
            $building->bin = $this->nextBuildingBin();

            $building->ebps_id = $ebpsId;
        } elseif ($building->trashed()) {
            $building->restore();
        }

        $building->ebps_id = $ebpsId;
        $building->construction_status = $constructionStatus;
        $ward = data_get($data, 'Ward');
        $locality = data_get($data, 'ToleName');

        if (!is_null($ward)) {
            $building->ward = $ward;
        }
        if (!is_null($locality)) {
            $building->house_locality = $locality;
        }
        $taxCode = data_get($data, 'tax_code');
        if (!is_null($taxCode)) {
            $building->tax_code = $taxCode;
        }
        $floors = $this->nullableInt(data_get($data, 'NoOfStorey'));
        if (!is_null($floors)) {
            $building->floor_count = (int) $floors; // "4" → 4
        }
        $functionalUseId = $this->resolveEbpsFunctionalUseId(data_get($data, 'buildingPurposeNm'));
        if ($functionalUseId) {
            $building->functional_use_id = $functionalUseId;
        }
        $structureTypeId = $this->resolveEbpsStructureTypeId(data_get($data, 'structureType'));
        if ($structureTypeId) {
            $building->structure_type_id = $structureTypeId;
        }

        // Use category ("Residential", etc.)
        $useCategoryName = (string) data_get($data, 'buildingPurposeNm'); // Residential
        if (!empty($useCategoryName)) {
            $useCategoryId = $this->resolveUseCategoryIdByName($useCategoryName);
            if ($useCategoryId) {
                $building->use_category_id = $useCategoryId;
            }
        }

        //prefer field footprint over designer footprint
        $footprintJson = data_get($data, 'Field_footprint')
            ?: data_get($data, 'Designer_footprint');

        $geomExpr = $this->buildMultiPolygonFromFootprint($footprintJson);

        if ($geomExpr) {

            $building->geom = $geomExpr;
        }

        $building->save();

        return $building;
    }

    protected function buildMultiPolygonFromFootprint(?string $footprintJson)
    {
        if (!$footprintJson) {
            return null;
        }

        // Decode JSON string → PHP array
        $points = json_decode($footprintJson, true);

        if (!is_array($points) || count($points) < 3) {
            // Not enough points to make a polygon
            return null;
        }

        $coords = [];

        foreach ($points as $pt) {
            // Your JSON sometimes uses "latitudeddd" instead of "latitude"
            $lat = $pt['latitude'] ?? $pt['latitudeddd'] ?? null;
            $lon = $pt['longitude'] ?? null;

            if ($lat === null || $lon === null) {
                continue;
            }

            $coords[] = [
                'lat' => (float) $lat,
                'lon' => (float) $lon,
            ];
        }

        // Need at least 3 valid points
        if (count($coords) < 3) {
            return null;
        }

        // Ensure polygon is closed (first point = last point)
        $first = $coords[0];
        $last = $coords[count($coords) - 1];

        if ($first['lat'] !== $last['lat'] || $first['lon'] !== $last['lon']) {
            $coords[] = $first;
        }

        // Build WKT: POLYGON((lon lat, lon lat, ...))
        $wktCoords = implode(',', array_map(
            fn($c) => $c['lon'] . ' ' . $c['lat'],
            $coords
        ));

        $wkt = "POLYGON(($wktCoords))";

        // Return expression: geometry(MultiPolygon, 4326)
        return DB::raw("ST_Multi(ST_GeomFromText('{$wkt}', 4326))");
    }

    protected function upsertOwnerFromSS(string $bin, array $data): void
    {
        $normalize = function ($value) {
            if (is_array($value)) {
                return implode(', ', array_filter(array_map('trim', $value)));
            }

            $parts = array_map('trim', explode(',', (string) $value));
            return implode(', ', array_filter($parts));
        };

        $ownerName = $normalize(data_get($data, 'HouseOwnerNm'));   // supports multiple
        $ownerGender = $normalize(data_get($data, 'gender'));         // supports multiple
        $phone = $normalize(data_get($data, 'contact_no'));     // supports multiple

        $now = now();

        // Check if an owner already exists for this BIN (active row)
        $query = DB::table('building_info.owners')->where('bin', $bin);
        $exists = $query->whereNull('deleted_at')->exists();   // if you use soft deletes

        if ($exists) {
            $query->update([
                'owner_name' => $ownerName,
                'owner_gender' => $ownerGender,
                'owner_contact' => $phone,
                'updated_at' => $now,
            ]);
        } else {

            DB::table('building_info.owners')->insert([
                'bin' => $bin,
                'owner_name' => $ownerName,
                'owner_gender' => $ownerGender,
                'owner_contact' => $phone,
                // add nid or other fields if you have them in payload
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }


    /*  protected function upsertSSContainmentFromEBPS(string $bin, array $data): ?string{

             if (
                 is_null(data_get($data, 'SepticTankLength')) &&
                 is_null(data_get($data, 'SepticTankWidth')) &&
                 is_null(data_get($data, 'SepticTankDepth')) &&
                 is_null(data_get($data, 'SepticTankLocationSanitation'))
             ) {
                 return null;
             }

             $now          = now();
             $rawLocation  = data_get($data, 'SepticTankLocationSanitation');
             $mappedLocation = $rawLocation;

             $length = data_get($data, 'SepticTankLength');
             $width  = data_get($data, 'SepticTankWidth');
             $depth  = data_get($data, 'SepticTankDepth');

             $existingLink = DB::table('building_info.build_contains')
                 ->where('bin', $bin)
                 ->first();



             if ($existingLink) {
                 // -------- UPDATE existing containment --------
                 $containmentId = $existingLink->containment_id;

                 DB::table('fsm.containments')
                     ->where('id', $containmentId)
                     ->update([
                         'location'    => $mappedLocation,
                         'tank_length' => $length,
                         'tank_width'  => $width,
                         'depth'       => $depth,
                         'updated_at'  => $now,
                     ]);

                 return $containmentId;
             }
             else {
                     $containmentId = $this->nextContainmentId();

                     DB::table('fsm.containments')->insert([
                         'id'          => $containmentId,
                         'location'    => $mappedLocation,
                         'tank_length' => $length,
                         'tank_width'  => $width,
                         'depth'       => $depth,
                         'created_at'  => $now,
                         'updated_at'  => $now,
                     ]);

                     DB::table('building_info.build_contains')->insert([
                         'bin'            => $bin,
                         'containment_id' => $containmentId,
                         'created_at'     => $now,
                         'updated_at'     => $now,
                     ]);

                     return $containmentId;
                 }

             // 2) No existing link → create new containment + pivot
             $containmentId = $this->nextContainmentId();

             DB::table('fsm.containments')->insert([
                 'id'          => $containmentId,
                 'location'    => $mappedLocation,
                 'tank_length' => $length,
                 'tank_width'  => $width,
                 'depth'       => $depth,
                 'created_at'  => $now,
                 'updated_at'  => $now,
             ]);

             DB::table('building_info.build_contains')->insert([
                 'bin'            => $bin,
                 'containment_id' => $containmentId,
                 'created_at'     => $now,
                 'updated_at'     => $now,
             ]);

             return $containmentId;
     } */

    private function resolveContainmentTypeIdFromOutlet(?string $outlet): ?int
    {
        $v = strtolower(trim((string) $outlet));

        $label = match (true) {
            str_contains($v, 'sewer') => 'Septic Tank connected to Sewer Network',
            str_contains($v, 'soak') => 'Septic Tank connected to Soak Pit',
            $v === 'none' || $v === '' || str_contains($v, 'without')
            => 'Septic Tank without Outlet Connection',
            default => 'Septic Tank with Unknown Outlet Connection', // safer
        };

        return DB::table('fsm.containment_types')
            ->where('type', $label)
            ->value('id');
    }

    protected function upsertSSContainmentFromEBPS(string $bin, array $data): ?string
    {
        // Super Structure payload keys
        $length = data_get($data, 'SepticTankLength');
        $width = data_get($data, 'SepticTankWidth');
        $depth = data_get($data, 'SepticTankDepth');
        $location = data_get($data, 'SepticTankLocationSanitation'); // SS key
        $outlet = data_get($data, 'SepticOutletpipe');             // e.g. "Soak Pit"

        // skip if no septic fields
        if ($length === null && $width === null && $depth === null && $location === null) {
            return null;
        }

        $now = now();
        $typeId = $this->resolveContainmentTypeIdFromOutlet($outlet); // helper below

        $existingLink = DB::table('building_info.build_contains')
            ->where('bin', $bin)
            ->first();

        if ($existingLink) {
            $containmentId = $existingLink->containment_id;

            DB::table('fsm.containments')
                ->where('id', $containmentId)
                ->update([
                    'type_id' => $typeId,
                    'location' => $location,
                    'tank_length' => $length,
                    'tank_width' => $width,
                    'depth' => $depth,
                    'updated_at' => $now,
                ]);

            return (string) $containmentId;
        }

        $containmentId = $this->nextContainmentId();

        DB::table('fsm.containments')->insert([
            'id' => $containmentId,
            'type_id' => $typeId,
            'location' => $location,
            'tank_length' => $length,
            'tank_width' => $width,
            'depth' => $depth,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('building_info.build_contains')->insert([
            'bin' => $bin,
            'containment_id' => $containmentId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (string) $containmentId;
    }


    protected function createSSContainmentInspectionAndQuestions(array $data): ?string
    {
        $ebpsId = data_get($data, 'Bldgprmt_TID');

        if (is_null($ebpsId)) {
            return null;
        }

        // 2) If payload has nothing inspection-related, skip insert
        // (adjust this list depending on what you consider "minimum")
        $allNull = (
            is_null(data_get($data, 'IsSepticTankSealed')) &&
            is_null(data_get($data, 'IsSepticCompartments')) &&
            is_null(data_get($data, 'IsSepticTankDepth')) &&
            is_null(data_get($data, 'IsLenGretDesign')) &&
            is_null(data_get($data, 'IsWidGretDesign')) &&
            is_null(data_get($data, 'IsLenSepticDouble')) &&
            is_null(data_get($data, 'IsChamberLength')) &&
            is_null(data_get($data, 'IsPartWallDepth')) &&
            is_null(data_get($data, 'OutletPipeConectionDesigner')) &&
            is_null(data_get($data, 'SepticTankLocationSanitation')) &&
            is_null(data_get($data, 'OutletPipeConnectSanitaion')) &&
            is_null(data_get($data, 'inspectedDate'))
        );

        if ($allNull) {
            return null;
        }

        if (!Schema::hasTable('fsm.containment_inspections')) {
            \Log::channel('ebps')->warning('Skipping EBPS containment inspection sync because table is missing', [
                'table' => 'fsm.containment_inspections',
                'ebps_id' => $ebpsId,
            ]);

            return null;
        }

        $now = now();

        // --- helpers ---
        $toBool = function ($v) {
            if (is_bool($v) || is_null($v))
                return $v;

            if (is_string($v)) {
                $vv = strtolower(trim($v));
                if ($vv === 'true' || $vv === '1' || $vv === 'yes')
                    return true;
                if ($vv === 'false' || $vv === '0' || $vv === 'no')
                    return false;
            }

            if (is_numeric($v))
                return ((int) $v) === 1;

            return null; // fallback
        };

        $toDate = function ($v) {
            if (empty($v))
                return null;
            try {
                // accepts "2025-11-18T16:34:01.177" or "2025-11-18"
                return Carbon::parse($v)->toDateString();
            } catch (\Throwable $e) {
                return null;
            }
        };

        // 3) Map payload -> table columns
        $payload = [
            'ebps_id' => (string) $ebpsId,

            'septic_tank_sealed' => $toBool(data_get($data, 'IsSepticTankSealed')),
            'septic_compartments' => $toBool(data_get($data, 'IsSepticCompartments')),
            'depth_of_septic_tank' => $toBool(data_get($data, 'IsSepticTankDepth')),
            'length_in_design' => $toBool(data_get($data, 'IsLenGretDesign')),
            'width_in_design' => $toBool(data_get($data, 'IsWidGretDesign')),
            'range_of_septic_tank' => $toBool(data_get($data, 'IsLenSepticDouble')),
            'septic_tank_chamber_requirement' => $toBool(data_get($data, 'IsChamberLength')),

            // NOTE: name mismatch in your DB schema vs payload; best-effort mapping:
            'holes_in_partition_wall' => $toBool(data_get($data, 'IsPartWallDepth')),

            'septic_tank_outlet_pipe' => data_get($data, 'OutletPipeConectionDesigner'),
            'septic_tank_location' => data_get($data, 'SepticTankLocationSanitation'),
            'septic_tank_manhole' => null, // no key in payload
            'date_of_manhole' => $toDate(data_get($data, 'inspectedDate')),

            'outlet_connection_design' => data_get($data, 'OutletPipeConectionDesigner'),
            'outlet_connection_field' => data_get($data, 'OutletPipeConnectSanitaion'),

            // keep your default false unless you set it elsewhere
            // 'compliance_status'            => false,

            'updated_at' => $now,
        ];

        // Remove nulls you don't want to overwrite (optional)
        // If you WANT nulls to overwrite, remove this filter.
        $payloadForUpdate = array_filter($payload, fn($v) => $v !== null);

        // 4) Upsert (update if exists else insert)
        $exists = DB::table('fsm.containment_inspections')
            ->where('ebps_id', (string) $ebpsId)
            ->exists();

        if ($exists) {
            DB::table('fsm.containment_inspections')
                ->where('ebps_id', (string) $ebpsId)
                ->update($payloadForUpdate);

            return (string) $ebpsId;
        }

        // Insert requires created_at
        $payload['created_at'] = $now;

        DB::table('fsm.containment_inspections')->insert($payload);

        return (string) $ebpsId;


    }

    protected function handleBuildingComplition(Request $request)
    {
        try {
            $data = $this->normalizeEbpsPayload($request->all(), 'Completion');
            /* dd('DATA RECEIVED', $data); */
            // EBPS id can come as Bldgprmt_tid OR Bldgprmt_TID
            $ebpsId = $data['Bldgprmt_TID'] ?? $data['Bldgprmt_tid'] ?? null;

            /* dd($ebpsId); */

            if (!$ebpsId) {
                return response()->json([
                    'success' => false,
                    'responseCode' => '422',
                    'error_code' => 'VALIDATION_ERROR',
                    'message' => 'Invalid EBPS payload. Flat table was not updated.',
                    'errors' => [
                        'Bldgprmt_TID' => ['Missing Bldgprmt_tid / Bldgprmt_TID in payload.'],
                    ],
                ], 422);
            }

            // normalize key so the rest of code uses one key
            $data['Bldgprmt_TID'] = $ebpsId;
            $data['BldgPrmt_TID'] = $ebpsId;

            $validationError = $this->validateIncomingPayload($data);
            if ($validationError) {
                return $validationError;
            }

            $this->insertCompletionDataInFlatTable($data);
            $this->processAfterResponse('Completion', $data);

            return $this->successResponse($data, 'Completion');

        } catch (\Throwable $e) {
            \Log::channel('ebps')->error('Failed inserting Completion flat table data', [
                'ebps_id' => $data['Bldgprmt_TID'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'responseCode' => '500',
                'error_code' => 'EXCEPTION',
                'message' => 'Failed to insert Completion data',
                'error_details' => $e->getMessage(),
            ], 500);
        }
    }

    protected function insertCompletionDataInFlatTable(array $data)
    {
        // ---------- 1) EBPS ID & image saving ----------
        $ebpsId = $data['Bldgprmt_TID'] ?? $data['Bldgprmt_tid'] ?? null;

        $image1 = null;
        $image2 = null;
        $image3 = null;

        if ($ebpsId) {
            $folder = 'ebps_photos/' . $ebpsId;

            // Always create folder (even if no valid images)
            Storage::disk('public')->makeDirectory($folder);

            $photos = $data['Photos'] ?? [];

            foreach ($photos as $index => $photo) {
                if ($index > 2) {
                    break; // only up to 3
                }

                $slot = $index + 1; // 1,2,3
                $base64 = $photo['Base64Image'] ?? null;
                $docFile = $photo['DocImgFile'] ?? null;

                // extension from DocImgFile or default jpg
                $ext = pathinfo($docFile ?? '', PATHINFO_EXTENSION);
                if (!$ext) {
                    $ext = 'jpg';
                }

                $fileName = 'image_' . $slot . '.' . $ext;
                $path = $folder . '/' . $fileName;

                if ($base64) {
                    try {
                        if (strpos($base64, 'base64,') !== false) {
                            $base64 = explode('base64,', $base64)[1];
                        }

                        $decoded = base64_decode($base64);
                        if ($decoded !== false) {
                            Storage::disk('public')->put($path, $decoded);

                            if ($slot === 1) {
                                $image1 = $path;
                            } elseif ($slot === 2) {
                                $image2 = $path;
                            } elseif ($slot === 3) {
                                $image3 = $path;
                            }
                        }
                    } catch (\Throwable $e) {
                        \Log::channel('ebps')->error('Error saving completion image', [
                            'ebps_id' => $ebpsId,
                            'slot' => $slot,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        // ---------- 2) Insert only fields that exist in completion payload ----------
        DB::table('ebps_flat_table.ebps_building_info')->updateOrInsert(
            [
                'bldgprmt_tid' => $ebpsId,
            ],
            [
                // IDs / meta
                'bldgprmt_tid' => $ebpsId,
                'transaction_type' => $data['TransactionType_Nm'] ?? null,
                'application_number' => $data['ApplicationNumber'] ?? null,
                'structure_type' => $this->resolveEbpsStructureTypeName(data_get($data, 'structureType')),

                // codes
                'road_code' => $data['RodeCode'] ?? null,
                'sewer_code' => $data['SewerCode'] ?? null,
                'ward' => data_get($data, 'Ward'),
                'map_sheet' => data_get($data, 'MapSheet'),
                'land_parcel' => data_get($data, 'LandPrcl'),
                'land_area_sq_ft' => data_get($data, 'LandAreaSqFt'),
                'land_area_sq_m' => data_get($data, 'LandAreaSqM'),

                // use & construction
                'functional_use' => $this->resolveEbpsFunctionalUseName(data_get($data, 'buildingPurposeNm')),
                'construction_date' => $data['Construction_Date'] ?? null,

                // septic dimensions (they’re in payload, even if null)
                'length' => isset($data['SepticTankLength']) ? (float) $data['SepticTankLength'] : null,
                'width' => isset($data['SepticTankWidth']) ? (float) $data['SepticTankWidth'] : null,
                'depth' => isset($data['SepticTankDepth']) ? (float) $data['SepticTankDepth'] : null,
                'first_chamber_length' => data_get($data, 'FirstChamberLength'),
                'septic_tank_location' => data_get($data, 'SepticTankLocation'),
                'septic_outlet_pipe' => data_get($data, 'SepticOutletpipe'),
                'no_of_users' => data_get($data, 'NoOfUser'),

                // outlet sanitation
                'outlet_pipe_connect_sanitation' => $data['OutletPipeConnectSanitaion'] ?? null,

                // owner & contact
                'owner' => $data['HouseOwnerNm'] ?? null,
                'gender' => isset($data['gender']) ? trim($data['gender']) : null,
                'contact_no' => $data['contact_no'] ?? null,
                'citizenship_number' => data_get($data, 'citizenshipNum'),
                'floor_count' => $this->nullableInt(data_get($data, 'NoOfStorey')),

                // location
                'location' => $data['Location'] ?? data_get($data, 'ToleName'),

                // footprints
                'lat_designer' => data_get($data, 'Designer_Latitude'),
                'long_designer' => data_get($data, 'Designer_Longitude'),
                'lat_ward' => data_get($data, 'Field_Latitude'),
                'long_ward' => data_get($data, 'Field_Longitude'),
                'ward_building_footprint' => $data['Field_footprint'] ?? null,
                'designer_building_footprint' => $data['Designer_footprint'] ?? null,
                'bldg_approve_date' => data_get($data, 'BldgApproveDate'),
                'submitted_at' => data_get($data, 'BldgApproveDate'),
                'issepticsealed' => data_get($data, 'IsSepticSealed'),
                'issepticcompartments' => data_get($data, 'IsSepticCompartments'),
                'isseptictankdepth' => data_get($data, 'IsSepticTankDepth'),
                'islengretdesign' => data_get($data, 'IsLenGretDesign') ?? data_get($data, 'isLenWidDesign'),
                'iswidgretdesign' => data_get($data, 'IsWidGretDesign') ?? data_get($data, 'isLenWidDesign'),
                'islensepticdouble' => data_get($data, 'IsLenSepticDouble'),
                'ischamberlength' => data_get($data, 'IsChamberLength'),
                'ispipeinoutletlevel' => data_get($data, 'IsPipeInOutletLevel'),
                'ispartwalldepth' => data_get($data, 'IsPartWallDepth'),
                'isinnoutletsection' => data_get($data, 'IsInNOutLetSection'),
                'inspecteddate' => data_get($data, 'inspectedDate'),

                // images
                'image_1' => $image1,
                'image_2' => $image2,
                'image_3' => $image3,
                'outlet_conn_to' => data_get($data, 'outletConnTo'),
                'islenwiddesign' => data_get($data, 'isLenWidDesign'),
                'septic_loc' => data_get($data, 'septicLoc'),

                // timestamps
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]
        );
    }

    protected function saveCompletionImagesByBin(string $bin, array $photos): void
    {
        if (empty($photos)) {
            return;
        }

        $folder = 'ebps_photos/' . $bin;
        Storage::disk('public')->makeDirectory($folder);

        foreach ($photos as $index => $photo) {
            if ($index > 2)
                break; // max 3 images

            $slot = $index + 1;
            $base64 = $photo['Base64Image'] ?? null;
            $docFile = $photo['DocImgFile'] ?? null;

            if (!$base64)
                continue;

            $ext = pathinfo($docFile ?? '', PATHINFO_EXTENSION) ?: 'jpg';
            $fileName = 'completion_' . $slot . '.' . $ext;
            $path = $folder . '/' . $fileName;

            try {
                if (str_contains($base64, 'base64,')) {
                    $base64 = explode('base64,', $base64)[1];
                }

                $decoded = base64_decode($base64);
                if ($decoded === false)
                    continue;

                Storage::disk('public')->put($path, $decoded);

            } catch (\Throwable $e) {
                \Log::channel('ebps')->error('Completion image save failed', [
                    'bin' => $bin,
                    'slot' => $slot,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function upsertCompletionBuildingFromEBPS(array $data): Building
    {
        $ebpsId = (string) (
            data_get($data, 'Bldgprmt_TID') ??
            data_get($data, 'Bldgprmt_tid') ??
            data_get($data, 'BldgPrmt_TID')
        );

        if ($ebpsId === '') {
            throw new \InvalidArgumentException('Bldgprmt_TID (EBPS ID) is required for Completion.');
        }

        $constructionStatus = 'Completion';
        $building = Building::withTrashed()->where('ebps_id', $ebpsId)->first();

        // ---------------- CASE 1: Not found → create new building + BIN ----------------
        if (!$building) {
            $building = new Building();

            $building->bin = $this->nextBuildingBin();

            $building->ebps_id = $ebpsId;
        } elseif ($building->trashed()) {
            $building->restore();
        }

        // ---------------- CASE 2: Found → update existing building ----------------
        $building->ebps_id = $ebpsId;
        $building->construction_status = $constructionStatus;

        // Completion payload uses Location (not ToleName usually)
        $ward = data_get($data, 'Ward');      // may be null in completion
        $locality = data_get($data, 'Location')   // completion payload
            ?? data_get($data, 'ToleName');   // fallback

        if (!is_null($ward)) {
            $building->ward = $ward;
        }
        if (!is_null($locality)) {
            $building->house_locality = $locality;
        }

        $taxCode = data_get($data, 'tax_code');
        if (!is_null($taxCode)) {
            $building->tax_code = $taxCode;
        }

        $floors = $this->nullableInt(data_get($data, 'NoOfStorey'));
        if (!is_null($floors)) {
            $building->floor_count = $floors;
        }

        $functionalUseId = $this->resolveEbpsFunctionalUseId(data_get($data, 'buildingPurposeNm'));
        if ($functionalUseId) {
            $building->functional_use_id = $functionalUseId;
        }
        $structureTypeId = $this->resolveEbpsStructureTypeId(data_get($data, 'structureType'));
        if ($structureTypeId) {
            $building->structure_type_id = $structureTypeId;
        }

        // Use category ("Residential", etc.)
        $useCategoryName = (string) data_get($data, 'buildingPurposeNm');
        if (!empty($useCategoryName)) {
            $useCategoryId = $this->resolveUseCategoryIdByName($useCategoryName);
            if ($useCategoryId) {
                $building->use_category_id = $useCategoryId;
            }
        }

        // Prefer field footprint over designer footprint
        $footprintJson = data_get($data, 'Field_footprint')
            ?: data_get($data, 'Designer_footprint');

        $geomExpr = $this->buildMultiPolygonFromFootprint($footprintJson);
        if ($geomExpr) {
            $building->geom = $geomExpr;
        }

        $building->save();

        return $building;

    }

    protected function upsertCompletionOwnerFromEBPS(string $bin, array $data): void
    {
        $normalize = function ($value) {
            if ($value === null)
                return null;

            if (is_array($value)) {
                $parts = array_filter(array_map('trim', $value));
                return $parts ? implode(', ', $parts) : null;
            }

            $parts = array_filter(array_map('trim', explode(',', (string) $value)));
            return $parts ? implode(', ', $parts) : null;
        };

        $ownerName = $normalize(data_get($data, 'HouseOwnerNm'));
        $ownerGender = $normalize(data_get($data, 'gender'));
        $phone = $normalize(data_get($data, 'contact_no'));
        $now = now();

        // If payload has nothing, skip (optional)
        if (is_null($ownerName) && is_null($ownerGender) && is_null($phone)) {
            return;
        }

        $query = DB::table('building_info.owners')->where('bin', $bin);
        $exists = $query->whereNull('deleted_at')->exists(); // if soft delete

        // Null-safe update (don’t wipe with null)
        $payload = array_filter([
            'owner_name' => $ownerName,
            'owner_gender' => $ownerGender,
            'owner_contact' => $phone,
            'updated_at' => $now,
        ], fn($v) => $v !== null && $v !== '');

        if ($exists) {
            $query->update($payload);
        } else {
            DB::table('building_info.owners')->insert($payload + [
                'bin' => $bin,
                'created_at' => $now,
            ]);
        }
    }
    protected function upsertCompletionContainmentFromEBPS(string $bin, array $data): ?string
    {
        // Completion often has septic fields null → skip when fully missing
        if (
            is_null(data_get($data, 'SepticTankLength')) &&
            is_null(data_get($data, 'SepticTankWidth')) &&
            is_null(data_get($data, 'SepticTankDepth')) &&
            is_null(data_get($data, 'SepticTankLocationSanitation'))
        ) {
            return null;
        }

        $now = now();

        $rawLocation = data_get($data, 'SepticTankLocationSanitation');
        $mappedLocation = $rawLocation; // or $this->mapContainmentLocation($rawLocation);

        $length = data_get($data, 'SepticTankLength');
        $width = data_get($data, 'SepticTankWidth');
        $depth = data_get($data, 'SepticTankDepth');

        // Check if BIN already linked to containment
        $existingLink = DB::table('building_info.build_contains')
            ->where('bin', $bin)
            ->first();

        // Null-safe update fields
        $update = array_filter([
            'location' => $mappedLocation,
            'tank_length' => $length,
            'tank_width' => $width,
            'depth' => $depth,
            'updated_at' => $now,
        ], fn($v) => $v !== null && $v !== '');

        if ($existingLink) {
            $containmentId = $existingLink->containment_id;

            DB::table('fsm.containments')
                ->where('id', $containmentId)
                ->update($update);

            return $containmentId;
        }

        // No link → create new containment + link
        $containmentId = $this->nextContainmentId();

        DB::table('fsm.containments')->insert(array_filter([
            'id' => $containmentId,
            'location' => $mappedLocation,
            'tank_length' => $length,
            'tank_width' => $width,
            'depth' => $depth,
            'created_at' => $now,
            'updated_at' => $now,
        ], fn($v) => $v !== null && $v !== ''));

        DB::table('building_info.build_contains')->insert([
            'bin' => $bin,
            'containment_id' => $containmentId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $containmentId;
    }


    protected function getStoryAdditionData()
    {
        return response()->json(['success' => false, 'message' => 'Not implemented'], 501);
    }

    protected function getBuildingAbhilehikaranData()
    {
        return response()->json(['success' => false, 'message' => 'Not implemented'], 501);
    }



}
