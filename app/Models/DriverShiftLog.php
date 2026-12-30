<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverShiftLog extends Model
{
    use HasFactory;

    protected $table = 'driver_shift_log';

    protected $fillable = [
        'driver_id',
        'vehicle_id',
        'codriver_id',
        'shift_changed_time',
        'start_log_time',
        'end_log_time',
        'start_log_time_unix',
        'end_log_time_unix',
        'current_shift_status',
        'location_name',
        'location_end',
        'odometer',
        'odometer_end',
        'engineHour',
        'notes',
        'message_reason',
        'shift_start',
        'cycle_start',
        'cycle_time',
        'system_entry',
        'driver_id_change',
        'vehicle_id_change',
        'current_shift_status_change',
        'start_log_time_change',
        'end_log_time_change',
        'location_name_change',
        'location_end_change',
        'odometer_change',
        'odometer_end_change',
        'shift_start_change',
        'cycle_start_change',
        'message_reason_change',
        'notes_change',
        'log_type',
        'accepted',
        'is_add_approved',
        'is_edit_approved',
        'is_assign_approved',
        'is_unidentified',
        'is_edit',
        'is_active',
        'created_by',
        'updated_by',
        'created_at',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function shiftStatusOption()
    {
        return $this->belongsTo(ListOption::class, 'current_shift_status', 'option_id')
            ->where('list_id', 'driving_status');
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function vehicleAssign()
    {
        return $this->hasMany(VehicleAssign::class, 'vechile_id', 'vehicle_id');
    }

    public function vehicleChange()
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id_change');
    }

    public function driver()
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function driverChange()
    {
        return $this->belongsTo(User::class, 'driver_id_change');
    }

    public function option()
    {
        return $this->belongsTo(ListOption::class, 'current_shift_status', 'option_id')
            ->where('list_id', 'driving_status');
    }

    public function logOption()
    {
        return $this->belongsTo(ListOption::class, 'current_shift_status_change', 'option_id')
            ->where('list_id', 'driving_status');
    }

    public function device()
    {
        return $this->belongsTo(Device::class, 'vehicle_id', 'vehicle_id');
    }
}
