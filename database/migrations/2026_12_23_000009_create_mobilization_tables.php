<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What usually has to be ready before the first work begins. The company changes it on the page of templates. */
    private const STANDARD = [
        'site' => ['Giriş yolunu hazırlamaq', 'Hasar çəkmək və nişanları qoymaq', 'Material boşaltma yerini hazırlamaq'],
        'utilities' => ['Müvəqqəti elektrik xəttini çəkmək', 'Müvəqqəti su xəttini çəkmək'],
        'supply' => ['Anbar və ya konteyner yerini ayırmaq', 'Alətlərin saxlanma yerini ayırmaq'],
        'crew' => ['Briqadaları təyin etmək', 'Texnikanı və operatorları təyin etmək', 'Sahələr üzrə məsul şəxsləri təyin etmək'],
        'start' => ['Təlimatlandırmanı keçirmək və qeydə almaq', 'İşə başlamaq üçün icazələri almaq'],
    ];

    public function up(): void
    {
        Schema::create('site_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->date('dated_on');
            $table->string('participants', 500);
            $table->text('state');
            $table->text('access_limits')->nullable();
            $table->text('measurements')->nullable();
            // What was found on the site is compared with the estimate like everything that was read from a drawing.
            $table->foreignId('drawing_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('preparations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->index()->constrained()->restrictOnDelete();
            $table->string('area', 10);
            $table->string('title', 200);
            $table->string('resource', 300)->nullable();
            // NULL when nobody knows it yet.
            $table->decimal('cost', 16, 2)->nullable();
            $table->foreignId('responsible_id')->index()->constrained('users')->restrictOnDelete();
            $table->date('planned_on');
            $table->string('status', 10)->default('new');
            $table->date('done_on')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->restrictOnDelete();
            // What shows that it is done. There may be files as well.
            $table->string('proof', 1000)->nullable();
            $table->string('skip_reason', 300)->nullable();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('form_key')->unique();
            $table->timestamps();
        });

        Schema::create('preparation_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            // The works by area. The person, the day and the cost are different on every site.
            $table->json('works');
            $table->timestamps();
        });
        DB::table('preparation_templates')->insert(['name' => 'Standart siyahı', 'works' => json_encode(self::STANDARD, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // What was found on the sites goes with the visits, and with it what was decided about it.
        $visits = DB::table('drawings')->where('kind', 'visit');
        foreach (DB::table('drawing_lines')->whereIn('drawing_id', $visits->clone()->select('id'))->pluck('id') as $found) {
            foreach (DB::table('differences')->whereJsonContains('lines', $found)->get(['id', 'project_id']) as $row) {
                DB::table('notifications')->where('subject', "difference:{$row->project_id}/d{$row->id}")->delete();
                DB::table('differences')->where('id', $row->id)->delete();
            }
        }
        // New tables count from 1 again: what is left of the old ones would be taken for something of the new ones.
        DB::table('attachments')->whereIn('attachable_type', ['visit', 'preparation'])->delete();
        DB::table('notifications')->where('type', 'preparation')->delete();
        Schema::dropIfExists('preparation_templates');
        Schema::dropIfExists('preparations');
        Schema::dropIfExists('site_visits');
        $visits->delete();
    }
};
