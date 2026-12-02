# Android Retrofit integration notes

Configure Retrofit with the deployed HTTPS API base URL:

`https://YOUR_API_HOST/api/`

For local emulator development use `http://10.0.2.2:8000/api/`. For a physical device, use a trusted development LAN only; never use the Laravel development server for public production traffic.

## Required Android changes

1. Add a login request/response model.
2. Add `POST login` to `ApiService`. Send `email`, `password`, and the selected `role` (`admin` or `employee`) to the shared `/api/login` endpoint.
3. Add an OkHttp interceptor that sends `Authorization: Bearer <token>` on authenticated requests.
4. Store the token in DataStore.
5. Replace local-only login navigation with API success handling.
6. Change `TaskRequest` to include `department_id` and `assigned_to`.
7. Use `MultipartBody.Part` for optional task attachments.
8. Add APIs for employee list and department list so dropdowns are populated from MySQL.
9. Fetch `/dashboard` for live admin statistics instead of hardcoded values.
10. Fetch `/profile` for the employee profile screen.

## Example endpoints for Retrofit

```kotlin
@POST("login")
suspend fun login(@Body request: LoginRequest): Response<LoginResponse>

@GET("tasks")
suspend fun getTasks(@Query("page") page: Int = 1): Response<PaginatedResponse<Task>>

@GET("dashboard")
suspend fun getDashboard(): Response<DashboardResponse>
```

For login, include `role` in the request body. The response includes a token for the selected profile; dual-role accounts may also receive separate `admin_token` and `employee_token` values. Authenticated requests must use the selected token. Task and chat list responses are paginated; follow the returned `current_page` and `last_page` metadata.

Do not hard-code credentials in the Android application.
