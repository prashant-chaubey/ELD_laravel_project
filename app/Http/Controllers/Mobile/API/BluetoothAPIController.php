<?php

namespace App\Http\Controllers\Mobile\API;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use App\Models\DriverShiftLog;
use App\Models\UserInfo;
use App\Models\RuleAssign;
use App\Models\BluetoothLogData;
use App\Models\RequestResponseLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class BluetoothAPIController extends Controller
{

    public function create(Request $request)
    {
        $driver = Auth::user();

        if (!$driver) {
            return response()->json([
                'status' => 'failure',
                'statusCode' => 401,
                'message' => 'Unauthorized access',
            ], 401);
        }

        $parent = $driver->parent;

        $timezone = $parent->timezone;

        $currentTime = Carbon::now()->setTimezone($timezone)->toDateTimeLocalString();

        $currentTime = Carbon::parse($currentTime);

        $requestLog = [
            'request_url' => $request->fullUrl(),
            'request_method' => $request->method(),
            'request_headers' => json_encode($request->headers->all()),
            'request_data' => json_encode($request->all()),
            'ip_address' => $request->ip(),
            'created_by' => $driver?->id,
        ];

        try {

            $request->validate([
                'start_log_time' => 'required|date',
                'end_log_time' => 'required|date|after:start_log_time',
                'vin' => 'required',
                'odometer' => 'required',
                'speed' => 'required',
                'latitude' => 'required',
                'longitude' => 'required',
                'engineHours' => 'required',
                'request_json' => 'required',
            ]);

            DB::beginTransaction();

            $vehicle = Vehicle::where('vin', $request->vin)
                ->select('id', 'name')
                ->first();

            $parent = $driver->parent;

            $timezone = $parent->timezone;

            $currentTime = Carbon::now()->setTimezone($timezone)->toDateTimeLocalString();

            $currentTime = Carbon::parse($currentTime);

            if (!$vehicle) {

                DB::rollBack();

                $responseData = [
                    'status' => 'failure',
                    'statusCode' => 404,
                    'message' => 'Vin does not exist',
                ];

                RequestResponseLog::create(array_merge($requestLog, [
                    'response_status' => 404,
                    'response_data' => json_encode($responseData),
                    'created_at' => $currentTime,
                ]));

                return response()->json($responseData, 404);
            }

            $driverId = $driver->id;
            $vehicleId = $vehicle->id;

            $startLogTime = Carbon::parse($request->start_log_time);
            $endLogTime = Carbon::parse($request->end_log_time);

            $startLogTimeUnix = $startLogTime->timestamp;
            $endLogTimeUnix = $endLogTime->timestamp;

            $rule_ids = RuleAssign::where('user_id', $driverId)
                ->pluck('rule_id');


            //This is bluetooth function

            bluetooth_log_add(
                $driverId,
                $startLogTime,
                $endLogTime,
                $currentTime
            );

            $locationName = fetchFullAddressName(
                $request->latitude,
                $request->longitude
            );



            $currentShift = $request->speed >= 5 ? 3 : 1;



            $latestDriving = DriverShiftLog::where('driver_id', $driverId)
                ->where('system_entry', 1)
                ->latest('start_log_time')
                ->first();

            $logCreate = DriverShiftLog::create([
                'driver_id' => $driverId,
                'vehicle_id' => $vehicleId,
                'shift_changed_time' => $currentTime,
                'start_log_time' => $startLogTime,
                'end_log_time' => $endLogTime,
                'start_log_time_unix' => $startLogTimeUnix,
                'end_log_time_unix' => $endLogTimeUnix,
                'current_shift_status' => $currentShift,
                'location_name' => $locationName,
                'location_end' => $locationName,
                'engineHour' => $request->engineHours,
                'odometer' => $request->odometer,
                'odometer_end' => $request->odometer,
                'system_entry' => 1,
                'log_type' => 1,
                'is_active' => 1,
                'is_edit' => 1,
                'accepted' => 1,
            ]);

            $shiftData = shift_cycle_start_check(
                $logCreate,
                $currentTime,
                $locationName,
                $rule_ids,
                0
            );

            $shiftStart = $shiftData[0];
            $cycleStart = $shiftData[1];

            $logCreate->update([
                'shift_start' => $shiftStart,
                'cycle_start' => $cycleStart,
            ]);

            $bluetoothLogData = BluetoothLogData::create([
                'driver_id' => $driverId,
                'vehicle_id' => $vehicleId,
                'log_data' => json_encode($request->all()),
                'request_json' => json_encode($request->request_json),
                'ip' => $request->ip(),
                'created_at' => $currentTime,
                'created_by' => $driverId,
            ]);

            DB::commit();

            $durationInSeconds = $endLogTime->diffInSeconds($startLogTime);

            $hours = floor($durationInSeconds / 3600);
            $minutes = floor(($durationInSeconds % 3600) / 60);
            $seconds = $durationInSeconds % 60;

            $duration = sprintf(
                '%02d:%02d:%02d',
                $hours,
                $minutes,
                $seconds
            );

            $timeData = driver_log_time(
                $driverId,
                $currentTime
            );

            if (
                !$latestDriving ||
                (
                    $latestDriving &&
                    $latestDriving->current_shift_status != $currentShift
                )
            ) {
                Http::post(
                    'https://eld.learningink.com/socket/broadcast-duty-status',
                    [
                        'sendType' => 'change-duty-status',
                        'driverId' => $driverId,
                        'vehicle' => $vehicle,
                        'duration' => $duration,
                        'shiftStatus' => $currentShift ?? 1,
                        'startLogTime' => $startLogTime->toISOString(),
                        'endLogTime' => $endLogTime->toISOString(),
                        'locationName' => $locationName,
                        'odometer' => $request->odometer,
                        'shift_time' => $timeData[4] ?? '00:00:00',
                        'cycle_time' => $timeData[6] ?? '00:00:00',
                        'break_time' => $timeData[8] ?? '00:00:00',
                        'drive_time' => $timeData[7] ?? '00:00:00',
                        'engineHours' => $request->engineHours,
                    ]
                );
            }

            $responseData = [
                'status' => 'success',
                'statusCode' => 200,
                'message' => 'Bluetooth log data inserted successfully',
                'data' => $bluetoothLogData,
            ];

            // Save request + response log
            RequestResponseLog::create(array_merge($requestLog, [
                'response_status' => 200,
                'response_data' => json_encode($responseData),
                'created_at' => $currentTime,
            ]));

            return response()->json($responseData, 200);
        } catch (ValidationException $th) {

            DB::rollBack();

            $responseData = [
                'status' => 'failure',
                'statusCode' => 422,
                'message' => 'Validation failed',
                'errors' => $th->errors(),
            ];

            RequestResponseLog::create(array_merge($requestLog, [
                'response_status' => 422,
                'response_data' => json_encode($responseData),
                'created_at' => $currentTime,
            ]));

            return response()->json($responseData, 422);
        } catch (\Throwable $th) {

            DB::rollBack();

            $responseData = [
                'status' => 'failure',
                'statusCode' => 500,
                'message' => 'Something went wrong',
                'error' => $th->getMessage(),
            ];

            RequestResponseLog::create(array_merge($requestLog, [
                'response_status' => 500,
                'response_data' => json_encode($responseData),
                'created_at' => $currentTime,

            ]));

            return response()->json($responseData, 500);
        }
    }

    public function create_bulk(Request $request)
    {
        $driver = Auth::user();

        if (!$driver) {
            return response()->json([
                'status' => 'failure',
                'statusCode' => 401,
                'message' => 'Unauthorized access',
            ], 401);
        }

        $timezone = $driver->parent?->timezone ?? config('app.timezone');

        $currentTime = Carbon::now()->setTimezone($timezone)->toDateTimeLocalString();
        $currentTime = Carbon::parse($currentTime);

        $requestLog = [
            'request_url' => $request->fullUrl(),
            'request_method' => $request->method(),
            'request_headers' => json_encode(collect($request->headers->all())
                ->except(['authorization', 'cookie'])
                ->all()),
            'request_data' => json_encode($request->all()),
            'ip_address' => $request->ip(),
            'created_by' => $driver->id,
        ];

        try {
            $validated = $request->validate($this->bulkRules($driver->id), [
                'driver_id.in' => 'driver_id does not match the logged in driver.',
            ]);

            // Oldest first, and drop exact repeats inside the same batch
            $records = collect($validated['records'])
                ->map(function ($record) {
                    $ts = (int) $record['data']['timestamp'];
                    $record['unix'] = $ts > 100000000000 ? intdiv($ts, 1000) : $ts;
                    return $record;
                })
                ->unique(fn($r) => $r['uid'] . '|' . $r['type'] . '|' . $r['unix'])
                ->sortBy('unix')
                ->values();

            $vehicles = Vehicle::whereIn('vin', $records->pluck('data.vin')->unique()->values())
                ->select('id', 'name', 'vin')
                ->get()
                ->keyBy(fn($v) => strtoupper($v->vin));

            $unknownVins = $records->pluck('data.vin')
                ->unique()
                ->reject(fn($vin) => $vehicles->has(strtoupper($vin)))
                ->values();

            if ($unknownVins->isNotEmpty()) {
                return $this->logAndRespond($requestLog, $currentTime, [
                    'status' => 'failure',
                    'statusCode' => 404,
                    'message' => 'Vin does not exist',
                    'errors' => ['vin' => $unknownVins],
                ], 404);
            }

            // Only live data (type 0) builds duty status logs.
            // UDRV (type 1) is stored raw and is not auto-assigned to the driver.
            $segments = $this->buildSegments($records->where('type', 0)->values(), $vehicles);

            // External address lookups happen before the transaction, so locks are not held
            foreach ($segments as &$segment) {
                $segment['location_start'] = fetchFullAddressName($segment['first']['lat'], $segment['first']['lng']);
                $segment['location_end'] = fetchFullAddressName($segment['last']['lat'], $segment['last']['lng']);
            }
            unset($segment);

            $result = DB::transaction(function () use ($request, $driver, $records, $vehicles, $segments, $currentTime, $timezone) {
                $driverId = $driver->id;

                // Stops two parallel uploads from the same driver creating duplicate logs
                $driver->newQuery()->whereKey($driverId)->lockForUpdate()->first();

                // 1. Raw records; the unique index ignores retried ones
                $rows = $records->map(fn($r) => [
                    'driver_id' => $driverId,
                    'vehicle_id' => $vehicles[strtoupper($r['data']['vin'])]->id,
                    'uid' => $r['uid'],
                    'record_type' => $r['type'],
                    'record_ts' => $r['unix'],
                    'log_data' => json_encode($r['data']),
                    'request_json' => json_encode($r),
                    'ip' => $request->ip(),
                    'created_at' => $currentTime,
                    'created_by' => $driverId,
                ]);

                $inserted = 0;
                foreach ($rows->chunk(200) as $chunk) {
                    $inserted += BluetoothLogData::insertOrIgnore($chunk->values()->all());
                }

                // 2. Duty status logs
                $latest = DriverShiftLog::where('driver_id', $driverId)
                    ->where('system_entry', 1)
                    ->latest('start_log_time')
                    ->first();

                $previousStatus = $latest?->current_shift_status;
                $ruleIds = RuleAssign::where('user_id', $driverId)->pluck('rule_id');
                $lastSegment = null;
                $firstStart = null;
                $lastEnd = null;

                foreach ($segments as $segment) {
                    $start = $this->toCompanyTime($segment['start_unix'], $timezone);
                    $end = $this->toCompanyTime($segment['end_unix'], $timezone);
                    $latestEnd = $latest ? Carbon::parse($latest->end_log_time) : null;

                    // Already covered (retry or late data): leave existing logs alone
                    if ($latestEnd && $end->lte($latestEnd)) {
                        continue;
                    }

                    if ($latestEnd && $start->lt($latestEnd)) {
                        $start = $latestEnd->copy();
                    }

                    // Treat as continuous if the gap is 5 minutes or less
                    $continuous = $latestEnd && ($start->timestamp - $latestEnd->timestamp) <= 300;

                    if (
                        $continuous
                        && $latest->current_shift_status == $segment['status']
                        && $latest->vehicle_id == $segment['vehicle']->id
                    ) {
                        $latest->update([
                            'end_log_time' => $end,
                            'end_log_time_unix' => $end->timestamp,
                            'location_end' => $segment['location_end'],
                            'odometer_end' => $segment['last']['odometer'],
                            'engineHour' => $segment['last']['engine_hours'] ?? $latest->engineHour,
                        ]);
                    } else {
                        // Close the previous status where the new one begins
                        if ($continuous) {
                            $latest->update([
                                'end_log_time' => $start,
                                'end_log_time_unix' => $start->timestamp,
                            ]);
                        }

                        $latest = DriverShiftLog::create([
                            'driver_id' => $driverId,
                            'vehicle_id' => $segment['vehicle']->id,
                            'shift_changed_time' => $start,
                            'start_log_time' => $start,
                            'end_log_time' => $end,
                            'start_log_time_unix' => $start->timestamp,
                            'end_log_time_unix' => $end->timestamp,
                            'current_shift_status' => $segment['status'],
                            'location_name' => $segment['location_start'],
                            'location_end' => $segment['location_end'],
                            'engineHour' => $segment['last']['engine_hours'] ?? null,
                            'odometer' => $segment['first']['odometer'],
                            'odometer_end' => $segment['last']['odometer'],
                            'system_entry' => 1,
                            'log_type' => 1,
                            'is_active' => 1,
                            'is_edit' => 1,
                            'accepted' => 1,
                        ]);

                        [$shiftStart, $cycleStart] = shift_cycle_start_check(
                            $latest,
                            $currentTime,
                            $segment['location_start'],
                            $ruleIds,
                            0
                        );

                        $latest->update([
                            'shift_start' => $shiftStart,
                            'cycle_start' => $cycleStart,
                        ]);
                    }

                    $firstStart ??= $start;
                    $lastEnd = $end;
                    $lastSegment = $segment;
                }

                if ($firstStart) {
                    bluetooth_log_add($driverId, $firstStart, $lastEnd, $currentTime);
                }

                return [
                    'inserted' => $inserted,
                    'previousStatus' => $previousStatus,
                    'lastSegment' => $lastSegment,
                    'latest' => $latest,
                ];
            }, 3);

            // Data is committed: a socket failure must not turn this into a 500
            $segment = $result['lastSegment'];

            if ($segment && $result['previousStatus'] != $segment['status']) {
                try {
                    $this->broadcastDutyStatus($driver->id, $segment, $result['latest'], $currentTime);
                } catch (\Throwable $e) {
                    Log::warning('Duty status broadcast failed', [
                        'driver_id' => $driver->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $this->logAndRespond($requestLog, $currentTime, [
                'status' => 'success',
                'statusCode' => 200,
                'message' => 'Bluetooth log data inserted successfully',
                'data' => [
                    'received' => count($validated['records']),
                    'inserted' => $result['inserted'],
                    'duplicates' => count($validated['records']) - $result['inserted'],
                    'uids' => $records->pluck('uid')->unique()->values(),
                ],
            ], 200);
        } catch (ValidationException $e) {
            return $this->logAndRespond($requestLog, $currentTime, [
                'status' => 'failure',
                'statusCode' => 422,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            report($e);

            return $this->logAndRespond($requestLog, $currentTime, [
                'status' => 'failure',
                'statusCode' => 500,
                'message' => 'Something went wrong',
            ], 500);
        }
    }

    private function bulkRules(int $driverId): array
    {
        return [
            'driver_id' => ['required', 'integer', Rule::in([$driverId])],
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.uid' => ['required', 'string', 'max:100'],
            'records.*.type' => ['required', 'integer', 'in:0,1'],
            'records.*.ts' => ['required', 'integer', 'min:1'],
            'records.*.data' => ['required', 'array'],
            'records.*.data.speed' => ['required', 'numeric', 'between:0,300'],
            'records.*.data.lat' => ['required', 'numeric', 'between:-90,90'],
            'records.*.data.lng' => ['required', 'numeric', 'between:-180,180'],
            'records.*.data.heading' => ['nullable', 'numeric', 'between:0,360'],
            'records.*.data.rpm' => ['nullable', 'integer', 'min:0'],
            'records.*.data.odometer' => ['required', 'numeric', 'min:0'],
            'records.*.data.engine_hours' => ['nullable', 'numeric', 'min:0'],
            'records.*.data.fuel_level' => ['nullable', 'numeric', 'min:0'],
            'records.*.data.vin' => ['required', 'string', 'max:17'],
            'records.*.data.timestamp' => ['required', 'integer', 'min:1'],
            'records.*.data.udrvTotal' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** Join consecutive records with the same status and vehicle into one segment. */
    private function buildSegments($records, $vehicles): array
    {
        $segments = [];

        foreach ($records as $record) {
            $data = $record['data'];
            $unix = $record['unix'];
            $status = $data['speed'] >= 5 ? 3 : 1;
            $vehicle = $vehicles[strtoupper($data['vin'])];
            $i = count($segments) - 1;
            $gapOk = $i >= 0 && $unix - $segments[$i]['end_unix'] <= 300;

            if ($gapOk && $segments[$i]['status'] === $status && $segments[$i]['vehicle']->id === $vehicle->id) {
                $segments[$i]['end_unix'] = $unix;
                $segments[$i]['last'] = $data;
                continue;
            }

            if ($gapOk) {
                $segments[$i]['end_unix'] = $unix;
            }

            $segments[] = [
                'status' => $status,
                'vehicle' => $vehicle,
                'start_unix' => $unix,
                'end_unix' => $unix,
                'first' => $data,
                'last' => $data,
            ];
        }

        return $segments;
    }

    /** Company wall-clock time, in the same form your old code stored it. */
    private function toCompanyTime(int $unix, string $timezone): Carbon
    {
        return Carbon::parse(
            Carbon::createFromTimestamp($unix, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i:s')
        );
    }

    private function broadcastDutyStatus(int $driverId, array $segment, $log, Carbon $currentTime): void
    {
        $start = Carbon::parse($log->start_log_time);
        $end = Carbon::parse($log->end_log_time);
        $seconds = abs($end->timestamp - $start->timestamp);
        $timeData = driver_log_time($driverId, $currentTime);

        Http::timeout(5)->post('https://eld.learningink.com/socket/broadcast-duty-status', [
            'sendType' => 'change-duty-status',
            'driverId' => $driverId,
            'vehicle' => $segment['vehicle'],
            'duration' => sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60),
            'shiftStatus' => $segment['status'],
            'startLogTime' => $start->toISOString(),
            'endLogTime' => $end->toISOString(),
            'locationName' => $segment['location_end'],
            'odometer' => $segment['last']['odometer'],
            'shift_time' => $timeData[4] ?? '00:00:00',
            'cycle_time' => $timeData[6] ?? '00:00:00',
            'break_time' => $timeData[8] ?? '00:00:00',
            'drive_time' => $timeData[7] ?? '00:00:00',
            'engineHours' => $segment['last']['engine_hours'] ?? null,
        ]);
    }

    private function logAndRespond(array $requestLog, Carbon $time, array $body, int $code)
    {
        RequestResponseLog::create(array_merge($requestLog, [
            'response_status' => $code,
            'response_data' => json_encode($body),
            'created_at' => $time,
        ]));

        return response()->json($body, $code);
    }

}
