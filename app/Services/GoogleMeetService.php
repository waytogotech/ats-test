<?php

namespace App\Services;

use App\Models\GoogleCalendarCredential;
use Carbon\Carbon;
use Google\Client as GoogleClient;
use Google\Service\Calendar;
use Google\Service\Calendar\ConferenceData;
use Google\Service\Calendar\ConferenceSolutionKey;
use Google\Service\Calendar\CreateConferenceRequest;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventAttendee;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Exception as GoogleServiceException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GoogleMeetService
{
    private function getGoogleClient(
        GoogleCalendarCredential $credential
    ): GoogleClient {
        $client = new GoogleClient();

        $client->setClientId(
            config('services.google_calendar.client_id')
        );

        $client->setClientSecret(
            config('services.google_calendar.client_secret')
        );

        $client->setRedirectUri(
            config('services.google_calendar.redirect_uri')
        );

        $client->setScopes([
            Calendar::CALENDAR_EVENTS,
        ]);

        $client->setAccessType('offline');

        $client->setAccessToken([
            'access_token' => $credential->access_token,
            'refresh_token' => $credential->refresh_token,
            'expires_in' => $credential->expires_at
                ? max(
                    0,
                    now()->diffInSeconds(
                        $credential->expires_at,
                        false
                    )
                )
                : 0,
            'created' => $credential->updated_at
                ? $credential->updated_at->timestamp
                : now()->timestamp,
        ]);

        if ($client->isAccessTokenExpired()) {
            $this->refreshAccessToken($client, $credential);
        }

        return $client;
    }

    private function refreshAccessToken(
        GoogleClient $client,
        GoogleCalendarCredential $credential
    ): void {
        if (empty($credential->refresh_token)) {
            throw new RuntimeException(
                'Google Calendar connection has expired. Please reconnect Google Calendar.'
            );
        }

        $newToken = $client->fetchAccessTokenWithRefreshToken(
            $credential->refresh_token
        );

        if (
            isset($newToken['error']) ||
            empty($newToken['access_token'])
        ) {
            Log::error('Google Calendar token refresh failed.', [
                'user_id' => $credential->user_id,
                'response' => $newToken,
            ]);

            throw new RuntimeException(
                $newToken['error_description']
                    ?? 'Unable to refresh Google Calendar access token.'
            );
        }

        $credential->update([
            'access_token' => $newToken['access_token'],
            'refresh_token' => $newToken['refresh_token']
                ?? $credential->refresh_token,
            'token_type' => $newToken['token_type']
                ?? $credential->token_type
                ?? 'Bearer',
            'scope' => $newToken['scope']
                ?? $credential->scope,
            'expires_at' => isset($newToken['expires_in'])
                ? now()->addSeconds((int) $newToken['expires_in'])
                : null,
        ]);

        $client->setAccessToken([
            'access_token' => $credential->access_token,
            'refresh_token' => $credential->refresh_token,
            'expires_in' => isset($newToken['expires_in'])
                ? (int) $newToken['expires_in']
                : 3600,
            'created' => now()->timestamp,
        ]);
    }

    private function getCredential(
        int $userId
    ): GoogleCalendarCredential {
        $credential = GoogleCalendarCredential::query()
            ->where('user_id', $userId)
            ->first();

        if (! $credential) {
            throw new RuntimeException(
                'Google Calendar is not connected. Please connect Google Calendar first.'
            );
        }

        return $credential;
    }

    public function createMeeting(
        int $userId,
        array $meetingData
    ): array {
        try {
            $credential = $this->getCredential($userId);
            $client = $this->getGoogleClient($credential);
            $calendarService = new Calendar($client);

            $calendarId = config(
                'services.google_calendar.calendar_id',
                'primary'
            );

            $timeZone = $meetingData['time_zone']
                ?? config('app.timezone', 'Asia/Kolkata');

            $startDateTime = $this->prepareDateTime(
                $meetingData['interview_date'],
                $meetingData['start_time'],
                $timeZone
            );

            $endDateTime = $this->prepareDateTime(
                $meetingData['interview_date'],
                $meetingData['end_time'],
                $timeZone
            );

            if ($endDateTime->lessThanOrEqualTo($startDateTime)) {
                throw new RuntimeException(
                    'Interview end time must be after start time.'
                );
            }

            $event = new Event();

            $event->setSummary(
                $meetingData['title'] ?? 'Candidate Interview'
            );

            $event->setDescription(
                $meetingData['description'] ?? null
            );

            if (! empty($meetingData['location'])) {
                $event->setLocation($meetingData['location']);
            }

            $eventStart = new EventDateTime();
            $eventStart->setDateTime($startDateTime->toRfc3339String());
            $eventStart->setTimeZone($timeZone);

            $eventEnd = new EventDateTime();
            $eventEnd->setDateTime($endDateTime->toRfc3339String());
            $eventEnd->setTimeZone($timeZone);

            $event->setStart($eventStart);
            $event->setEnd($eventEnd);

            $attendees = $this->prepareAttendees(
                $meetingData['attendees'] ?? []
            );

            if (! empty($attendees)) {
                $event->setAttendees($attendees);
            }

            $conferenceSolutionKey = new ConferenceSolutionKey();
            $conferenceSolutionKey->setType('hangoutsMeet');

            $createConferenceRequest = new CreateConferenceRequest();
            $createConferenceRequest->setRequestId(
                (string) Str::uuid()
            );
            $createConferenceRequest->setConferenceSolutionKey(
                $conferenceSolutionKey
            );

            $conferenceData = new ConferenceData();
            $conferenceData->setCreateRequest(
                $createConferenceRequest
            );

            $event->setConferenceData($conferenceData);

            $createdEvent = $calendarService->events->insert(
                $calendarId,
                $event,
                [
                    'conferenceDataVersion' => 1,
                    'sendUpdates' => ! empty($attendees)
                        ? 'all'
                        : 'none',
                ]
            );

            $createdEvent = $this->waitForConferenceData(
                $calendarService,
                $calendarId,
                $createdEvent
            );

            $meetingLink = $this->extractMeetingLink($createdEvent);

            if (! $meetingLink) {
                throw new RuntimeException(
                    'Google Calendar event was created, but Google Meet link could not be generated.'
                );
            }

            return [
                'meeting_link' => $meetingLink,
                'google_calendar_event_id' => $createdEvent->getId(),
                'google_meet_conference_id' => $createdEvent
                    ->getConferenceData()
                    ?->getConferenceId(),
                'calendar_event_link' => $createdEvent->getHtmlLink(),
                'start_at' => $startDateTime->toDateTimeString(),
                'end_at' => $endDateTime->toDateTimeString(),
            ];
        } catch (Throwable $e) {
            Log::error('Google Meet creation failed.', [
                'user_id' => $userId,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            throw $e;
        }
    }


    public function updateMeeting(
        int $userId,
        string $googleCalendarEventId,
        array $meetingData
    ): array {
        try {
            $credential = $this->getCredential($userId);
            $client = $this->getGoogleClient($credential);
            $calendarService = new Calendar($client);

            $calendarId = config(
                'services.google_calendar.calendar_id',
                'primary'
            );

            $timeZone = $meetingData['time_zone']
                ?? config('app.timezone', 'Asia/Kolkata');

            $startDateTime = $this->prepareDateTime(
                $meetingData['interview_date'],
                $meetingData['start_time'],
                $timeZone
            );

            $endDateTime = $this->prepareDateTime(
                $meetingData['interview_date'],
                $meetingData['end_time'],
                $timeZone
            );

            if ($endDateTime->lessThanOrEqualTo($startDateTime)) {
                throw new RuntimeException(
                    'Interview end time must be after start time.'
                );
            }

            $event = $calendarService->events->get(
                $calendarId,
                $googleCalendarEventId
            );

            $event->setSummary(
                $meetingData['title'] ?? 'Candidate Interview'
            );

            $event->setDescription(
                $meetingData['description'] ?? null
            );

            $event->setLocation(
                ! empty($meetingData['location'])
                    ? $meetingData['location']
                    : null
            );

            $eventStart = new EventDateTime();
            $eventStart->setDateTime($startDateTime->toRfc3339String());
            $eventStart->setTimeZone($timeZone);

            $eventEnd = new EventDateTime();
            $eventEnd->setDateTime($endDateTime->toRfc3339String());
            $eventEnd->setTimeZone($timeZone);

            $event->setStart($eventStart);
            $event->setEnd($eventEnd);

            $attendees = $this->prepareAttendees(
                $meetingData['attendees'] ?? []
            );

            $event->setAttendees($attendees);

            /*
             * Existing conferenceData ko event object par preserve rakha gaya hai,
             * isliye reschedule/update par Google Meet URL change nahi hoga.
             */
            $updatedEvent = $calendarService->events->update(
                $calendarId,
                $googleCalendarEventId,
                $event,
                [
                    'conferenceDataVersion' => 1,
                    'sendUpdates' => ! empty($attendees)
                        ? 'all'
                        : 'none',
                ]
            );

            $meetingLink = $this->extractMeetingLink($updatedEvent);

            if (! $meetingLink) {
                throw new RuntimeException(
                    'Google Calendar event was updated, but Google Meet link could not be found.'
                );
            }

            return [
                'meeting_link' => $meetingLink,
                'google_calendar_event_id' => $updatedEvent->getId(),
                'google_meet_conference_id' => $updatedEvent
                    ->getConferenceData()
                    ?->getConferenceId(),
                'calendar_event_link' => $updatedEvent->getHtmlLink(),
                'start_at' => $startDateTime->toDateTimeString(),
                'end_at' => $endDateTime->toDateTimeString(),
            ];
        } catch (Throwable $e) {
            Log::error('Google Meet update failed.', [
                'user_id' => $userId,
                'google_calendar_event_id' => $googleCalendarEventId,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            throw $e;
        }
    }

    public function deleteMeeting(
        int $userId,
        string $googleCalendarEventId
    ): bool {
        try {
            $credential = $this->getCredential($userId);
            $client = $this->getGoogleClient($credential);
            $calendarService = new Calendar($client);

            $calendarId = config(
                'services.google_calendar.calendar_id',
                'primary'
            );

            $calendarService->events->delete(
                $calendarId,
                $googleCalendarEventId,
                [
                    'sendUpdates' => 'all',
                ]
            );

            return true;
        } catch (GoogleServiceException $e) {
            /*
             * Event Google Calendar se pehle hi delete ho chuka ho to local
             * interview operation ko fail nahi karna chahiye.
             */
            if ((int) $e->getCode() === 404) {
                Log::warning('Google Calendar event was already deleted.', [
                    'user_id' => $userId,
                    'google_calendar_event_id' => $googleCalendarEventId,
                ]);

                return true;
            }

            Log::error('Google Meet deletion failed.', [
                'user_id' => $userId,
                'google_calendar_event_id' => $googleCalendarEventId,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            throw $e;
        } catch (Throwable $e) {
            Log::error('Google Meet deletion failed.', [
                'user_id' => $userId,
                'google_calendar_event_id' => $googleCalendarEventId,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            throw $e;
        }
    }

    private function prepareDateTime(
        string $interviewDate,
        string $time,
        string $timeZone
    ): Carbon {
        try {
            return Carbon::parse(
                $interviewDate . ' ' . $time,
                $timeZone
            );
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Invalid interview date, time, or time zone.'
            );
        }
    }

    private function prepareAttendees(array $attendees): array
    {
        return collect($attendees)
            ->filter(function ($attendee) {
                if (is_string($attendee)) {
                    return filter_var(
                        $attendee,
                        FILTER_VALIDATE_EMAIL
                    );
                }

                return is_array($attendee)
                    && ! empty($attendee['email'])
                    && filter_var(
                        $attendee['email'],
                        FILTER_VALIDATE_EMAIL
                    );
            })
            ->map(function ($attendee) {
                $eventAttendee = new EventAttendee();

                if (is_string($attendee)) {
                    $eventAttendee->setEmail($attendee);

                    return $eventAttendee;
                }

                $eventAttendee->setEmail($attendee['email']);

                if (! empty($attendee['name'])) {
                    $eventAttendee->setDisplayName(
                        $attendee['name']
                    );
                }

                return $eventAttendee;
            })
            ->values()
            ->all();
    }

    private function waitForConferenceData(
        Calendar $calendarService,
        string $calendarId,
        Event $event
    ): Event {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $statusCode = $event
                ->getConferenceData()
                ?->getCreateRequest()
                ?->getStatus()
                ?->getStatusCode();

            if ($statusCode === 'success') {
                return $event;
            }

            if ($statusCode === 'failure') {
                throw new RuntimeException(
                    'Google Meet conference generation failed.'
                );
            }

            if ($this->extractMeetingLink($event)) {
                return $event;
            }

            usleep(500000);

            $event = $calendarService->events->get(
                $calendarId,
                $event->getId()
            );
        }

        return $event;
    }

    private function extractMeetingLink(Event $event): ?string
    {
        $conferenceData = $event->getConferenceData();

        if ($conferenceData) {
            foreach ($conferenceData->getEntryPoints() ?? [] as $entryPoint) {
                if (
                    $entryPoint->getEntryPointType() === 'video'
                    && $entryPoint->getUri()
                ) {
                    return $entryPoint->getUri();
                }
            }
        }

        return $event->getHangoutLink() ?: null;
    }
}