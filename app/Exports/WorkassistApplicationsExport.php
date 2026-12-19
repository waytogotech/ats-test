<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class WorkassistApplicationsExport implements FromCollection, WithHeadings
{
    protected $applications;

    public function __construct($applications)
    {
        $this->applications = $applications;
    }

  public function collection()
{
    return collect($this->applications)->map(function ($app) {
        return [
            'Application ID' => $app['application_id'] ?? '',
            'Job Source' => $app['job_source'] ?? '',
            'ATS Job ID' => $app['ats_job_id'] ?? '',
            'Workassist Job ID' => $app['workassist_job_id'] ?? '',
            'Candidate Name' => $app['candidate']['name'] ?? '',
            'Email' => $app['candidate']['email'] ?? '',
            'Mobile' => $app['candidate']['mobile_number'] ?? '',
            'Job Title' => $app['job']['job_title'] ?? '',
            'Recruiter Name' => $app['job']['recruiter']['name'] ?? '',
            'Recruiter Email' => $app['job']['recruiter']['email'] ?? '',
            'Location' => $app['job']['location'] ?? '',
            'Status' => $app['status'] ?? '',
            'Applied On' => $app['applied_on'] ?? '',
        ];
    });
}

public function headings(): array
{
    return [
        'Application ID',
        'Job Source',
        'ATS Job ID',
        'Workassist Job ID',
        'Candidate Name',
        'Email',
        'Mobile',
        'Job Title',
        'Recruiter Name',
        'Recruiter Email',
        'Location',
        'Status',
        'Applied On',
    ];
}
}
