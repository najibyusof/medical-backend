<?php

namespace Database\Seeders;

use App\Models\ClinicalReferenceRange;
use Illuminate\Database\Seeder;

class ClinicalReferenceRangeSeeder extends Seeder
{
    public function run(): void
    {
        $ranges = [
            ['metric' => 'systolic', 'label' => 'Systolic blood pressure', 'unit' => 'mmHg', 'min_value' => 90, 'max_value' => 120, 'context' => null],
            ['metric' => 'diastolic', 'label' => 'Diastolic blood pressure', 'unit' => 'mmHg', 'min_value' => 60, 'max_value' => 80, 'context' => null],
            ['metric' => 'heart_rate', 'label' => 'Heart rate', 'unit' => 'bpm', 'min_value' => 60, 'max_value' => 100, 'context' => null],
            ['metric' => 'blood_glucose', 'label' => 'Fasting blood glucose', 'unit' => 'mmol/L', 'min_value' => 3.9, 'max_value' => 6.1, 'context' => 'fasting'],
            ['metric' => 'blood_glucose', 'label' => 'Random blood glucose', 'unit' => 'mmol/L', 'min_value' => 3.9, 'max_value' => 7.8, 'context' => 'random'],
            ['metric' => 'blood_glucose', 'label' => 'Postprandial blood glucose', 'unit' => 'mmol/L', 'min_value' => 3.9, 'max_value' => 7.8, 'context' => 'postprandial'],
            ['metric' => 'temperature_c', 'label' => 'Body temperature', 'unit' => 'C', 'min_value' => 36.1, 'max_value' => 37.2, 'context' => null],
            ['metric' => 'spo2', 'label' => 'Oxygen saturation', 'unit' => '%', 'min_value' => 95, 'max_value' => 100, 'context' => null],
            ['metric' => 'bmi', 'label' => 'Body mass index', 'unit' => 'kg/m2', 'min_value' => 18.5, 'max_value' => 24.9, 'context' => null],
        ];

        foreach ($ranges as $range) {
            $exists = ClinicalReferenceRange::query()
                ->where('metric', $range['metric'])
                ->when($range['context'] === null, fn ($q) => $q->whereNull('context'), fn ($q) => $q->where('context', $range['context']))
                ->exists();

            if (! $exists) {
                ClinicalReferenceRange::create($range + ['active' => true]);
            }
        }
    }
}
