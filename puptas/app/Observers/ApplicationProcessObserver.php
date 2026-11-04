<?php

namespace App\Observers;

use App\Events\ApplicantQueueUpdated;
use App\Models\ApplicationProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ApplicationProcessObserver
{
    /**
     * Handle the ApplicationProcess "created" event.
     */
    public function created(ApplicationProcess $applicationProcess): void
    {
        $this->clearDashboardCache();
        $this->fireApplicantQueueUpdated($applicationProcess);
    }

    /**
     * Handle the ApplicationProcess "updated" event.
     */
    public function updated(ApplicationProcess $applicationProcess): void
    {
        $this->clearDashboardCache();
        $this->fireApplicantQueueUpdated($applicationProcess);
    }

    /**
     * Handle the ApplicationProcess "deleted" event.
     */
    public function deleted(ApplicationProcess $applicationProcess): void
    {
        $this->clearDashboardCache();
    }

    /**
     * Handle the ApplicationProcess "restored" event.
     */
    public function restored(ApplicationProcess $applicationProcess): void
    {
        $this->clearDashboardCache();
    }

    /**
     * Handle the ApplicationProcess "force deleted" event.
     */
    public function forceDeleted(ApplicationProcess $applicationProcess): void
    {
        $this->clearDashboardCache();
    }

    /**
     * Fire the ApplicantQueueUpdated broadcast event.
     * Errors are caught and logged so broadcast failures never affect the originating DB write.
     */
    protected function fireApplicantQueueUpdated(ApplicationProcess $applicationProcess): void
    {
        try {
            $application = $applicationProcess->application;
            $pipelineStatus = $application->pipeline_status ?? 'unknown';

            event(new ApplicantQueueUpdated(
                stage: $applicationProcess->stage,
                pipeline_status: $pipelineStatus,
                application_id: $applicationProcess->application_id,
            ));
        } catch (\Throwable $e) {
            Log::error('[Broadcast] ApplicantQueueUpdated failed', [
                'application_process_id' => $applicationProcess->id,
                'stage'                  => $applicationProcess->stage,
                'error'                  => $e->getMessage(),
            ]);
        }
    }

    /**
     * Clear the dashboard and applications cache tags.
     */
    protected function clearDashboardCache(): void
    {
        try {
            Cache::tags(['dashboard', 'applications'])->flush();
        } catch (\BadMethodCallException $e) {
            Cache::forget('applicants_with_applications');
            Cache::forget('application_summary');
        }
    }
}
