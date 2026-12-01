<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Image Library's main table: one row per distinct picture, with everything an agent or a teacher searches on.
 *
 * WHY A NEW TABLE
 * Pictures used by decks live in study_deck_images as raw bytes with no title, tags, licence or concept, so nothing
 * could be searched or reused. The Document Library (document_master) holds files for a different job and content_master
 * (31k mixed rows, three competing discriminators) is the wrong base. The Image Library is its own thing: own tables,
 * API, search and storage. config/image_library.php holds the controlled vocabulary the columns below are filled from.
 *
 * TENANCY
 * sub_institute_id owns the row; 1 is the platform layer. visibility is `platform` (every school reads it) or
 * `tenant_private` (only the owning school). A school's own uploads never leave that school.
 *
 * WHAT IS DENORMALISED ON PURPOSE
 * license_tier, allow_deck and allow_video repeat what LicenseGate decided (the full decision, creator and credit line are
 * in image_library_provenance), so the commonest search filters - "usable in a video" - are one indexed table, not a join.
 *
 * SEARCH
 * retrieval_text is generated from the descriptive columns and carries the FULLTEXT index. This database is MariaDB 10.11,
 * which has no ngram parser and no vector type, so search is FULLTEXT + filters (+ a PHP re-rank once embeddings exist).
 *
 * ids are bigint like every other table here; (sub_institute_id, sha256) is unique so one school never stores a picture twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_library_assets', function (Blueprint $table) {
            $table->id();
            // signed integer, like content_master / study_deck_images on this schema
            $table->integer('sub_institute_id');
            $table->string('visibility', 16)->default('tenant_private'); // platform | tenant_private
            // candidate (ingested, not yet described) | quarantine (a human must decide) | active (listed) | rejected | archived | takedown
            $table->string('status', 16)->default('candidate');

            // Where it came from.
            $table->string('source_system', 32);   // commons | nasa | ncert | own | upload ...
            $table->string('source_asset_id', 191)->nullable();
            $table->string('source_url', 2048)->nullable();

            // What it is, in words.
            $table->string('title', 255);
            $table->string('caption', 255)->nullable();
            $table->string('alt_text', 500)->nullable();
            $table->text('long_description')->nullable();
            $table->text('teaches')->nullable();
            $table->json('keywords_en')->nullable();
            $table->json('synonyms')->nullable();
            $table->json('keywords_i18n')->nullable();   // {"hi": [...], "gu": [...]}
            $table->json('depicts')->nullable();         // [{"label": "...", "qid": "Q..."}]
            $table->mediumText('retrieval_text')->nullable();

            // What kind of picture (vocabulary in config/image_library.php).
            $table->string('image_type', 32)->nullable();
            $table->string('style', 32)->nullable();
            $table->string('background', 16)->nullable();
            $table->boolean('has_text')->default(false);
            $table->json('label_langs')->nullable();
            $table->text('ocr_text')->nullable();
            $table->boolean('has_alpha')->default(false);

            // The file.
            $table->string('format', 8);
            $table->boolean('is_vector')->default(false);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->decimal('aspect_ratio', 8, 4)->nullable();
            $table->unsignedBigInteger('byte_size')->default(0);
            $table->string('resolution_tier', 16)->nullable(); // below_floor | standard | hd | uhd | vector
            $table->unsignedTinyInteger('quality_score')->nullable();

            // Safety and accuracy.
            $table->string('age_ok', 8)->default('review');      // ok | review | reject
            $table->json('sensitivity_tags')->nullable();
            $table->string('india_fit', 8)->nullable();
            $table->string('accuracy_status', 24)->default('unreviewed');
            $table->string('ai_model', 64)->nullable();
            $table->string('prompt_version', 32)->nullable();
            $table->decimal('ai_confidence', 4, 3)->nullable();

            // Licence, denormalised from LicenseGate for fast filtering.
            $table->string('license_tier', 12)->default('UNKNOWN');
            $table->boolean('allow_deck')->default(false);
            $table->boolean('allow_video')->default(false);

            // Identity and de-duplication.
            $table->char('sha256', 64);
            $table->char('phash64', 16)->nullable();
            $table->unsignedBigInteger('canonical_asset_id')->nullable();

            // Embedding of retrieval_text, filled by the enrichment job (same shape as content_master.embedding*).
            $table->json('embedding')->nullable();
            $table->string('embedding_model', 64)->nullable();
            $table->string('embedding_version', 32)->nullable();

            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->integer('created_by')->nullable();
            $table->integer('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['sub_institute_id', 'sha256'], 'uq_image_library_assets_school_sha256');
            $table->index(['visibility', 'status'], 'idx_image_library_assets_listing');
            $table->index(['sub_institute_id', 'status'], 'idx_image_library_assets_school_status');
            $table->index('image_type', 'idx_image_library_assets_type');
            $table->index('style', 'idx_image_library_assets_style');
            $table->index('accuracy_status', 'idx_image_library_assets_accuracy');
            $table->index(['source_system', 'source_asset_id'], 'idx_image_library_assets_source');
            $table->index('license_tier', 'idx_image_library_assets_tier');
            $table->index('phash64', 'idx_image_library_assets_phash');
            $table->index('canonical_asset_id', 'idx_image_library_assets_canonical');
        });

        // MariaDB / MySQL FULLTEXT (no ngram parser on MariaDB, as document_master's own migration found).
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE image_library_assets ADD FULLTEXT idx_image_library_retrieval (retrieval_text)');
            DB::statement('ALTER TABLE image_library_assets ADD FULLTEXT idx_image_library_title (title, caption, alt_text)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('image_library_assets');
    }
};
