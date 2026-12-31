<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Models\FamilyMember;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class NotifyUpcomingAppointments extends Command
{
    protected $signature = 'appointments:notify {--days=2 : Days ahead to remind}';

    protected $description = 'Send in-app reminders for upcoming appointments within the given number of days';

    public function handle(NotificationService $notifications): int
    {
        $days = max(1, (int) $this->option('days'));
        $from = now()->toDateString();
        $until = now()->addDays($days)->toDateString();

        $appointments = Appointment::query()
            ->whereDate('appointment_date', '>=', $from)
            ->whereDate('appointment_date', '<=', $until)
            ->whereIn('status', ['scheduled', 'confirmed'])
            ->with('patient')
            ->get();

        $sent = 0;

        foreach ($appointments as $appointment) {
            if (! $appointment->patient) {
                continue;
            }

            $cacheKey = 'appointment-notified:'.$appointment->id.':'.$appointment->appointment_date->toDateString();

            if (Cache::has($cacheKey)) {
                continue;
            }

            $members = FamilyMember::query()
                ->where('family_id', $appointment->patient->family_id)
                ->where('status', 'active')
                ->with('user')
                ->get();

            foreach ($members as $member) {
                if (! $member->user) {
                    continue;
                }

                $notifications->toUser(
                    $member->user,
                    'appointment_reminder',
                    'Upcoming appointment',
                    sprintf('%s for %s on %s', $appointment->title, $appointment->patient->full_name, $appointment->appointment_date->toDateString()),
                    [
                        'appointment_id' => $appointment->ulid,
                        'patient_id' => $appointment->patient->ulid,
                        'appointment_date' => $appointment->appointment_date->toDateString(),
                    ]
                );
                $sent++;
            }

            Cache::put($cacheKey, true, now()->addDay());
        }

        $this->info("Sent {$sent} appointment reminder(s).");

        return self::SUCCESS;
    }
}
