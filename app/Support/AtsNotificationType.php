<?php

namespace App\Support;

class AtsNotificationType
{
    public const MODULE_USERS = 'users';
    public const MODULE_JOBS = 'jobs';
    public const MODULE_CANDIDATES = 'candidates';
    public const MODULE_APPLICATIONS = 'applications';
    public const MODULE_PIPELINES = 'pipelines';
    public const MODULE_INTERVIEWS = 'interviews';
    public const MODULE_OFFERS = 'offers';
    public const MODULE_APPROVALS = 'approvals';

    public const PROCESS_JOB_APPROVAL = 'job_approval';

    public const PROCESS_CANDIDATE_APPROVAL =
        'candidate_cv_approval';

    public const PROCESS_PIPELINE_STAGE =
        'pipeline_stage_change';

    public const PROCESS_INTERVIEW =
        'interview';

    public const PROCESS_OFFER =
        'offer';
}