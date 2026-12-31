<?php

namespace Database\Seeders;

use App\Models\LabCategory;
use App\Models\LabTestCatalog;
use Illuminate\Database\Seeder;

class LabCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            'diabetes' => ['name' => 'Diabetes Monitoring', 'sort_order' => 1],
            'renal' => ['name' => 'Renal Function', 'sort_order' => 2],
            'lipid' => ['name' => 'Lipid Profile', 'sort_order' => 3],
            'haematology' => ['name' => 'Haematology', 'sort_order' => 4],
            'electrolytes' => ['name' => 'Electrolytes', 'sort_order' => 5],
            'liver' => ['name' => 'Liver Function', 'sort_order' => 6],
            'thyroid' => ['name' => 'Thyroid', 'sort_order' => 7],
            'general' => ['name' => 'General / Other', 'sort_order' => 8],
        ];

        $catIds = [];
        foreach ($categories as $slug => $data) {
            $cat = LabCategory::updateOrCreate(['slug' => $slug], $data);
            $catIds[$slug] = $cat->id;
        }

        $tests = [
            // code, name, category, unit, low, high, reference text
            ['HBA1C', 'HbA1c', 'diabetes', '%', 4.0, 5.6, '4.0 - 5.6'],
            ['GLU_FASTING', 'Fasting Blood Glucose', 'diabetes', 'mmol/L', 3.9, 6.1, '3.9 - 6.1'],
            ['GLU_RANDOM', 'Random Blood Glucose', 'diabetes', 'mmol/L', 3.9, 7.8, '3.9 - 7.8'],
            ['CREAT', 'Creatinine', 'renal', 'umol/L', 62, 106, '62 - 106'],
            ['EGFR', 'eGFR', 'renal', 'mL/min/1.73m2', 90, null, '>= 90'],
            ['UREA', 'Urea', 'renal', 'mmol/L', 2.5, 6.7, '2.5 - 6.7'],
            ['CHOL', 'Total Cholesterol', 'lipid', 'mmol/L', null, 5.2, '< 5.2'],
            ['HDL', 'HDL Cholesterol', 'lipid', 'mmol/L', 1.0, null, '>= 1.0'],
            ['LDL', 'LDL Cholesterol', 'lipid', 'mmol/L', null, 3.4, '< 3.4'],
            ['TG', 'Triglycerides', 'lipid', 'mmol/L', null, 1.7, '< 1.7'],
            ['HB', 'Haemoglobin', 'haematology', 'g/dL', 13.0, 17.0, '13.0 - 17.0'],
            ['WCC', 'White Cell Count', 'haematology', 'x10^9/L', 4.0, 11.0, '4.0 - 11.0'],
            ['PLT', 'Platelets', 'haematology', 'x10^9/L', 150, 400, '150 - 400'],
            ['NA', 'Sodium', 'electrolytes', 'mmol/L', 135, 145, '135 - 145'],
            ['K', 'Potassium', 'electrolytes', 'mmol/L', 3.5, 5.1, '3.5 - 5.1'],
            ['CL', 'Chloride', 'electrolytes', 'mmol/L', 98, 107, '98 - 107'],
            ['ALT', 'ALT', 'liver', 'U/L', null, 45, '< 45'],
            ['AST', 'AST', 'liver', 'U/L', null, 35, '< 35'],
            ['TSH', 'TSH', 'thyroid', 'mIU/L', 0.4, 4.0, '0.4 - 4.0'],
        ];

        foreach ($tests as [$code, $name, $cat, $unit, $low, $high, $text]) {
            LabTestCatalog::updateOrCreate(
                ['code' => $code],
                [
                    'lab_category_id' => $catIds[$cat],
                    'name' => $name,
                    'default_unit' => $unit,
                    'default_reference_low' => $low,
                    'default_reference_high' => $high,
                    'default_reference_text' => $text,
                    'result_type' => 'numeric',
                    'active' => true,
                ]
            );
        }
    }
}
