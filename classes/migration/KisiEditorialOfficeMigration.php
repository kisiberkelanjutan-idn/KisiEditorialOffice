<?php

namespace APP\plugins\generic\kisiEditorialOffice\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class KisiEditorialOfficeMigration extends Migration
{
    public const TABLE_NAME = 'kisi_editorial_checklists';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE_NAME)) {
            return;
        }

        Schema::create(self::TABLE_NAME, static function (Blueprint $table): void {
            $table->bigIncrements('checklist_id');
            $table->bigInteger('context_id');
            $table->bigInteger('submission_id');
            $table->integer('stage_id');
            $table->bigInteger('review_round_id')->default(0);
            $table->bigInteger('decision_id')->default(0);
            $table->integer('target_decision')->nullable();
            $table->longText('checked_items_json')->nullable();
            $table->longText('auto_snapshot_json')->nullable();
            $table->text('editor_note')->nullable();
            $table->bigInteger('updated_by_user_id')->default(0);
            $table->timestamps();

            $table->unique(
                ['context_id', 'submission_id', 'stage_id', 'review_round_id', 'decision_id'],
                'kisi_eo_ctx_sub_stg_rnd_dec_uq'
            );
            $table->index(['context_id', 'submission_id'], 'kisi_eo_ctx_sub_idx');
        });
    }

    public function down(): void
    {
    }
}
