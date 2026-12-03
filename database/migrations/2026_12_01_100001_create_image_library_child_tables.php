<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tables that hang off an Image Library picture.
 *
 * image_library_files       The stored objects of one picture: the immutable original and its renditions (thumbnail,
 *                           preview, HD...). `is_public` says whether the object sits under the public CDN prefix (fine
 *                           for CC0 / CC BY pictures a deck or video renderer fetches directly) or behind signed URLs
 *                           (CC BY-SA, publisher textbook pictures, a school's private uploads).
 * image_library_alignments  Which curriculum a picture teaches. The ids are the same columns content_master uses
 *                           (standard_id, subject_id, chapter_id, topic_id, concept_id), so a deck builder that knows a
 *                           concept id can ask for its pictures directly. One picture, many alignments.
 * image_library_provenance  The licence ledger, one row per picture: raw licence label, the LicenseGate decision, creator,
 *                           the ready-made credit line, who verified it and when. Kept apart from the descriptive columns
 *                           so a licence re-check or a takedown never touches the description.
 * image_library_review_log  Every status change, with who and why. Append-only.
 * image_library_usage       Which deck / video used which picture. It is what makes "used in N decks" true and a takedown
 *                           tractable: disable a picture, then find every deck that needs regenerating.
 *
 * content_id is deliberately NOT a foreign key: content_master is a shared legacy table whose rows are deleted by many
 * other code paths (the same reason study_deck_image_links has none). asset_id IS a foreign key and cascades.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_library_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('kind', 16); // original | thumb | preview | hd | uhd
            $table->string('disk', 32);
            $table->string('path', 512);
            $table->boolean('is_public')->default(false);
            $table->string('mime_type', 64);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedBigInteger('byte_size')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['asset_id', 'kind'], 'uq_image_library_files_kind');
            $table->foreign('asset_id', 'fk_image_library_files_asset')
                ->references('id')->on('image_library_assets')->cascadeOnDelete();
        });

        Schema::create('image_library_alignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('board', 32)->nullable();
            $table->integer('standard_id')->nullable();
            $table->integer('subject_id')->nullable();
            $table->integer('chapter_id')->nullable();
            $table->integer('topic_id')->nullable();
            $table->integer('concept_id')->nullable();
            $table->string('relevance', 12)->default('primary'); // primary | supporting
            $table->decimal('confidence', 4, 3)->nullable();
            $table->string('source', 8)->default('human');       // human | ai
            $table->integer('created_by')->nullable();
            $table->timestamps();

            $table->index('asset_id', 'idx_image_library_alignments_asset');
            $table->index(['standard_id', 'subject_id'], 'idx_image_library_alignments_class');
            $table->index('chapter_id', 'idx_image_library_alignments_chapter');
            $table->index('topic_id', 'idx_image_library_alignments_topic');
            $table->index('concept_id', 'idx_image_library_alignments_concept');
            $table->foreign('asset_id', 'fk_image_library_alignments_asset')
                ->references('id')->on('image_library_assets')->cascadeOnDelete();
        });

        Schema::create('image_library_provenance', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('license_code', 191);           // the label as the source gave it
            $table->string('license_url', 512)->nullable();
            $table->string('license_tier', 12);
            $table->string('license_decision', 12);        // allow | quarantine | deny
            $table->string('license_reason', 255)->nullable();
            $table->boolean('credit_required')->default(false);
            $table->boolean('unmodified_only')->default(false);
            $table->string('creator', 255)->nullable();
            $table->string('creator_url', 512)->nullable();
            $table->text('attribution_text')->nullable();  // ready to paste on a credits slide / end-card
            $table->json('third_party_flags')->nullable(); // minor_person, brand_logo, copyright_mark, identifiable_person ...
            $table->boolean('ai_generated')->default(false);
            $table->timestamp('retrieved_at')->nullable();
            $table->string('verification_status', 16)->default('unverified'); // unverified | verified | quarantined | revoked
            $table->timestamp('verified_at')->nullable();
            $table->integer('verified_by')->nullable();
            $table->timestamps();

            $table->unique('asset_id', 'uq_image_library_provenance_asset');
            $table->index('license_tier', 'idx_image_library_provenance_tier');
            $table->index('verification_status', 'idx_image_library_provenance_verification');
            $table->foreign('asset_id', 'fk_image_library_provenance_asset')
                ->references('id')->on('image_library_assets')->cascadeOnDelete();
        });

        Schema::create('image_library_review_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->integer('user_id')->nullable();
            $table->string('action', 32);                  // ingested | approved | rejected | needs_fix | verified | edited | archived | takedown | restored
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->string('note', 1000)->nullable();
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asset_id', 'created_at'], 'idx_image_library_review_log_asset');
            $table->foreign('asset_id', 'fk_image_library_review_log_asset')
                ->references('id')->on('image_library_assets')->cascadeOnDelete();
        });

        Schema::create('image_library_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('usage_type', 12);              // deck | video | manual
            $table->integer('content_id')->nullable();     // content_master.id (not a foreign key, see above)
            $table->integer('sub_institute_id')->nullable();
            $table->string('query', 255)->nullable();      // what was searched for, to improve retrieval later
            $table->timestamp('created_at')->useCurrent();

            $table->index(['asset_id', 'usage_type'], 'idx_image_library_usage_asset');
            $table->index('content_id', 'idx_image_library_usage_content');
            $table->foreign('asset_id', 'fk_image_library_usage_asset')
                ->references('id')->on('image_library_assets')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_library_usage');
        Schema::dropIfExists('image_library_review_log');
        Schema::dropIfExists('image_library_provenance');
        Schema::dropIfExists('image_library_alignments');
        Schema::dropIfExists('image_library_files');
    }
};
