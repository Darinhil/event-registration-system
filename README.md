# Event Registration System

Laravel 12 API and Vue 3/Vite frontend for attendee registration, QR passes, and event check-in.

## Run locally

### Backend

```powershell
cd backend
copy .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

The seeded admin account is `admin@example.com` / `password` for local development only.

### Frontend

```powershell
cd frontend
npm install
npm run dev
```

Copy `frontend/.env.example` to `frontend/.env` if the API is hosted somewhere other than `http://localhost:8000/api`.

## Structure

- `backend/app/Http`: controllers, requests, and API resources
- `backend/app/Models`: users, events, registrations, check-ins, and personnel records
- `backend/app/Services`: registration, QR payload, and check-in workflows
- `frontend/src/components`: registration form, QR tools, and `personnel/` portal pages
- `frontend/src/views`: public, attendee, and admin routes
- `frontend/src/stores`: Pinia state for auth, registration, and check-in

## Test

```powershell
cd backend
php artisan test        # API and rules (SQLite in memory)

cd ../frontend
npm run lint            # code checks (ESLint)
npm test                # unit tests for helpers (Vitest)
npm run test:e2e        # browser tests (Playwright): starts its own servers on ports 8010 and 5180
npm run test:visual     # screenshots of 21 pages, desktop and phone, compared with a baseline (style work)
npm run build           # must succeed before deploying
```

To try everything by hand on your own copy, `php artisan db:seed --class=TestEventSeeder` (in `backend`) adds "Test Event: Everything Day" happening today, with a gift desk, questions after check-in and 12 guests (`test.guest01@example.com` … `test.guest12@example.com`, password `Example-Pass-123`, codes `TEST-01` … `TEST-12`), plus two finished events with the same guests for the no-show tab. Run it again on another day to move the event to that day.

The browser tests use a throwaway database (`backend/database/e2e.sqlite`, rebuilt from `E2eSeeder` on every run) and the installed Chrome, so they never touch your own data. For style changes, take the baseline first with `npx playwright test --project=visual --project=visual-phone --update-snapshots`, then run `npm run test:visual` after each change to see every page that moved. Baselines show today's dates, so they are not committed and not run on GitHub. GitHub runs the other checks on every push and pull request (`.github/workflows/ci.yml`), with the backend tests on both SQLite and MySQL.

## Deploy

1. Backend `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, the database, and `ADMIN_EMAIL` / `ADMIN_PASSWORD` for the first Master Admin.
2. `composer install --no-dev --optimize-autoloader`, `php artisan key:generate` (first time only), `php artisan migrate --force`, `php artisan db:seed --force` (first time only), `php artisan storage:link`, `php artisan config:cache`, `php artisan route:cache`.
3. Frontend `.env`: `VITE_API_URL` and `VITE_PUBLIC_APP_URL`, then `npm ci` and `npm run build`. Serve `dist/` with all unknown paths falling back to `index.html`.
4. Serve both over HTTPS: browsers only allow the QR scanner's camera on HTTPS.

## Sending email

"Forgot password?" emails a 6-digit code (valid 15 minutes, 5 tries). Mail goes out through a Gmail account:

1. On that Google account, turn on 2-Step Verification (Google Account → Security).
2. Create an App Password: Google Account → Security → App passwords (or https://myaccount.google.com/apppasswords), name it "Event system", and copy the 16 letters.
3. In `backend/.env`, set `MAIL_USERNAME` and `MAIL_FROM_ADDRESS` to that Gmail address, paste the 16 letters into `MAIL_PASSWORD` (no spaces), and change `MAIL_MAILER=log` to `MAIL_MAILER=smtp`.
4. Run `php artisan config:clear` (or `config:cache` in production).

Until then (`MAIL_MAILER=log`) emails are written to `backend/storage/logs/laravel.log`, which is handy for testing. Gmail allows about 500 emails a day. Accounts without an email can't get a code: a Master Admin sets a new password for staff on Admin Accounts; attendees who signed up with only a phone number would need text messages (an SMS service), which is not set up.

## Access rules

- Roles that can open the admin workspace are listed once in `User::STAFF_ROLES` (mirrored in `frontend/src/stores/auth.js`).
- The event pages in the admin workspace are for Master Admins and Event Admins. All staff get the Personnel Portal; supervisors (`admin`, `manager`) approve requests addressed to them, and Master Admins act as HR.
- Master Admins (`admin`) see every event; other staff roles only see and check in to events they created (`EventPolicy`).
- Attendees can only view, edit, cancel, or self check-in their own registration. A registration's QR payload is the check-in credential, so it is never served publicly.
- Sign-in, sign-up and password changes are rate limited to 10 requests per minute per IP.
- Teams and approvals (Admin Accounts → Teams & approvals, and Assign on each account): every finance voucher and budget belongs to a team (project). The owner must be a **Maker** in that team; then the team's **Checker**, **Verifier** and **Approver** sign a voucher, and its **Checker**, **Reviewer** and **Approver** sign a budget, each step by a different person (`App\Support\Approvals`). A person can hold several authorities in several teams. Master Admins can sign any step; documents sent before teams existed finish under the old role rules.
- Master Admins sign in with a code from an authenticator app (Google Authenticator, Microsoft Authenticator…) after their password. They set it up at their first sign-in and get 8 one-time backup codes for a lost phone; another Master Admin can reset it from Admin Accounts (edit the account). Which roles must use it is `TWO_FACTOR_ROLES` in `backend/.env` (default `admin`).
