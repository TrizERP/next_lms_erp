<?php

namespace App\Providers;

use App\Events\Lms\ExamSubmitted;
use App\Events\Pal\ConceptOutcomeRecorded;
use App\Listeners\CareerIntelligence\GenerateAssessmentEvidenceListener;
use App\Listeners\CareerIntelligence\GeneratePalEvidenceListener;
use App\Listeners\TrackQueuedAiGeneration;
use Illuminate\Auth\Events\Registered;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        ExamSubmitted::class => [
            GenerateAssessmentEvidenceListener::class,
        ],
        ConceptOutcomeRecorded::class => [
            GeneratePalEvidenceListener::class,
        ],
        // A study document / presentation job really pushed to the queue gets its ai_generation_runs row (never for a dropped duplicate).
        JobQueued::class => [
            TrackQueuedAiGeneration::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();
    }
}
