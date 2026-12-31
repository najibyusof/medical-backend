<?php

namespace Database\Seeders;

use App\Models\DocumentCategory;
use Illuminate\Database\Seeder;

class DocumentCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['name' => 'Blood Test Reports', 'name_ms' => 'Laporan Ujian Darah', 'slug' => 'blood-test-reports'],
            ['name' => 'Medical Reports', 'name_ms' => 'Laporan Perubatan', 'slug' => 'medical-reports'],
            ['name' => 'Prescriptions', 'name_ms' => 'Preskripsi', 'slug' => 'prescriptions'],
            ['name' => 'Discharge Summaries', 'name_ms' => 'Ringkasan Discaj', 'slug' => 'discharge-summaries'],
            ['name' => 'X-ray Reports', 'name_ms' => 'Laporan X-ray', 'slug' => 'x-ray-reports'],
            ['name' => 'CT Scan Reports', 'name_ms' => 'Laporan CT Scan', 'slug' => 'ct-scan-reports'],
            ['name' => 'MRI Reports', 'name_ms' => 'Laporan MRI', 'slug' => 'mri-reports'],
            ['name' => 'ECG Reports', 'name_ms' => 'Laporan ECG', 'slug' => 'ecg-reports'],
            ['name' => 'Referral Letters', 'name_ms' => 'Surat Rujukan', 'slug' => 'referral-letters'],
            ['name' => 'Physiotherapy Reports', 'name_ms' => 'Laporan Fisioterapi', 'slug' => 'physiotherapy-reports'],
            ['name' => 'Other Medical Documents', 'name_ms' => 'Dokumen Perubatan Lain', 'slug' => 'other-medical-documents'],
        ];

        foreach ($categories as $index => $category) {
            $model = DocumentCategory::firstOrNew(['slug' => $category['slug']]);
            $model->fill($category + ['sort_order' => $index + 1]);
            if (empty($model->ulid)) {
                $model->ulid = (string) \Illuminate\Support\Str::ulid();
            }
            $model->save();
        }
    }
}
