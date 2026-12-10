# ECL API Quick Reference

Production base URL: `https://YOUR_API_HOST/api`

For local development, use your local Laravel API URL.

All authenticated endpoints use `Authorization: Bearer TOKEN`.

## Login

`POST /login`

```json
{"email":"employee@ecl.gov.in","password":"YOUR_PASSWORD","role":"employee"}
```

Returns a Sanctum bearer token. A password is required for every role. New and updated passwords must be at least 12 characters; OTP login is not used.
The token expires 60 minutes after login and is not extended by API activity. Login with valid credentials on an inactive account returns HTTP 403 with an admin-contact message.

## Dashboard

`GET /dashboard`

Returns:
- total
- pending
- in_progress
- completed
- overdue
- tasks_by_department
- employee_discussions
- active_workforce

Department records are shared organization-wide. `GET /departments` requires authentication and returns the same active department list regardless of the signed-in user. Only administrators can request inactive departments with `?include_inactive=1`.

## Employees

`GET /employees` returns the current administrator's direct and shared team members.

`GET /employees/available` (administrator only) lists active employee accounts that are not already in that administrator's team.

`POST /employees/{id}/attach` adds an existing employee account to the administrator's team. This creates a team link, not another user account, so multiple administrators can assign tasks to the same employee login.

`POST /employees` continues to create a new account and requires a unique email address.

## Task filters

`GET /tasks?status=Pending&page=1&per_page=25`

`GET /tasks?department_id=1`

`GET /tasks?assigned_to=4`

`GET /tasks?search=database`

Employees automatically receive only their assigned tasks. Dashboard access is restricted to administrators and managers.
Task and employee-task lists use Laravel pagination (25 records by default, maximum 100). Chat message lists return up to 50 records per page with pagination metadata.
`GET /employee/tasks?active_only=1&per_page=100` returns only the signed-in employee's `Pending` and `In Progress` tasks, with the same pagination metadata.

## Create task

`POST /admin/tasks` as multipart or JSON, with an administrator or manager token.

Fields:
- title required
- description
- department_id
- assigned_to
- status: Pending (the only allowed initial state)
- due_date: YYYY-MM-DD, today or later
- attachment: optional file, max 10 MB

Attachments are stored privately. Download with `GET /tasks/{task}/attachments/{attachment}` and the same bearer token; the requester must be able to view the task.

When changing an employee's email or password with `PUT /employees/{id}`, include the acting administrator's `current_password`. Changing a password revokes the target account's existing Sanctum tokens.

## Comments

`GET /tasks/{id}/comments`

`POST /tasks/{id}/comments`

```json
{"comment":"Clarification needed on the safety audit guidelines."}
```

## Employee task status

`PUT /employee/tasks/{id}`

```json
{"status":"In Progress"}
```

## Device notifications

`POST /device-token` (authenticated)

```json
{"device_token":"FCM_DEVICE_TOKEN","platform":"android"}
```

The Android app obtains an FCM registration token and the authenticated API stores it for the signed-in user. Task assignment and task status updates send push notifications to registered devices.
Active-task reminders are sent hourly from 9:30 AM through 5:30 PM India time for tasks in `Pending` or `In Progress`. The Android app keeps one ongoing notification per active task and removes it when completion is requested, the task is reassigned/deleted, or the task leaves an active status.

To enable delivery from Laravel:

1. In Firebase Console, create/download a Firebase Admin SDK service-account JSON for the same Firebase project used by the Android app.
2. Store that JSON outside the repository and set `FIREBASE_CREDENTIALS` in the backend `.env` to its absolute path.
3. Keep the service-account JSON private; never use the Android `google-services.json` as server credentials.
4. Ensure the API login is authenticated before registering a device token; `/device-token` and `/update-fcm-token` require a Sanctum bearer token.
