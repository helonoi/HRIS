<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Polanya sama dengan di SaveEmployee, dan alasannya ada di sana.
        DB::statement(<<<'SQL'
            ALTER TABLE employees ADD CONSTRAINT employees_employee_number_digits_check
                CHECK (regexp_replace(employee_number, '[^!-,/-~]+', '', 'g') !~ '^[0-9]{16}$')
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE employees DROP CONSTRAINT employees_employee_number_digits_check');
    }
};
