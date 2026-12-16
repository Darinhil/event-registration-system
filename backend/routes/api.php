<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminCompliancePolicyController;
use App\Http\Controllers\AdminTrainingController;
use App\Http\Controllers\AttendeeImportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CheckInController;
use App\Http\Controllers\ComplianceController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FinanceBudgetController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\FinanceVoucherController;
use App\Http\Controllers\FormBuilderController;
use App\Http\Controllers\GiftController;
use App\Http\Controllers\OfflineCheckInController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\OvertimeController;
use App\Http\Controllers\PersonnelProfileController;
use App\Http\Controllers\ProcurementController;
use App\Http\Controllers\OrganisationController;
use App\Http\Controllers\StaffRequestController;
use App\Http\Controllers\SystemSettingsController;
use App\Http\Controllers\TimesheetController;
use App\Http\Controllers\TrainingController;
use Illuminate\Support\Facades\Route;

// Throttled per IP to slow down password guessing and account spam.
Route::middleware('throttle:10,1')->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
    Route::post('/auth/two-factor', [AuthController::class, 'twoFactor']);
});
// Each request sends an email, so fewer are allowed.
Route::post('/auth/forgot-password', [AuthController::class, 'sendResetCode'])->middleware('throttle:5,1');
Route::get('/events', [EventController::class, 'index']);
Route::get('/events/{event}/banner', [EventController::class, 'banner'])->name('events.banner');
Route::get('/events/{event}', [EventController::class, 'show']);
Route::get('/events/{event}/form', [EventController::class, 'form']);
Route::get('/settings', [SystemSettingsController::class, 'show']);

Route::middleware(['auth:sanctum', 'password.changed'])->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [UserController::class, 'show']);
    Route::get('/me/sessions', [SessionController::class, 'index']);
    Route::delete('/me/sessions/others', [SessionController::class, 'destroyOthers'])->middleware('throttle:10,1');
    Route::get('/me/profile-photo', [UserController::class, 'profilePhoto']);
    Route::post('/me/profile', [UserController::class, 'updateProfile']);
    Route::patch('/me/password', [UserController::class, 'updatePassword'])->middleware('throttle:10,1');
    Route::post('/registrations', [RegistrationController::class, 'store'])->middleware('throttle:30,1');
    Route::get('/registrations/{registration}', [RegistrationController::class, 'show']);
    Route::get('/registrations/{registration}/qr', [RegistrationController::class, 'qr']);
    Route::put('/registrations/{registration}', [RegistrationController::class, 'update']);
    Route::put('/registrations/{registration}/after-check-in', [RegistrationController::class, 'answerAfterCheckIn'])->middleware('throttle:30,1');
    Route::delete('/registrations/{registration}', [RegistrationController::class, 'destroy']);
    Route::post('/check-ins', [CheckInController::class, 'store'])->middleware('throttle:120,1');
    Route::post('/check-ins/preview', [CheckInController::class, 'preview']);

    // Personnel portal: a staff member's own compliance requirements.
    Route::middleware('can:use-personnel-portal')->group(function (): void {
        Route::get('/me/compliances', [ComplianceController::class, 'index']);
        Route::post('/me/compliances/{policy}/complete', [ComplianceController::class, 'complete'])->middleware('throttle:30,1');
        Route::get('/me/training', [TrainingController::class, 'index']);
        Route::get('/me/training/{course}', [TrainingController::class, 'show']);
        Route::post('/me/training/{course}/lessons/{lesson}/complete', [TrainingController::class, 'completeLesson']);
        Route::get('/me/training/{course}/quiz', [TrainingController::class, 'quiz']);
        Route::post('/me/training/{course}/quiz', [TrainingController::class, 'submitQuiz'])->middleware('throttle:20,1');
        Route::get('/me/overtime', [OvertimeController::class, 'index']);
        Route::post('/me/overtime', [OvertimeController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/me/overtime/supervisors', [OvertimeController::class, 'supervisors']);
        Route::get('/me/overtime/approvals', [OvertimeController::class, 'approvals']);
        Route::post('/overtime/{overtime}/cancel', [OvertimeController::class, 'cancel']);
        Route::post('/overtime/{overtime}/decision', [OvertimeController::class, 'decide']);
        Route::prefix('/me/timesheets/{year}/{month}')->whereNumber(['year', 'month'])->group(function (): void {
            Route::get('/', [TimesheetController::class, 'show']);
            Route::put('/', [TimesheetController::class, 'save'])->middleware('throttle:60,1');
            Route::post('/submit', [TimesheetController::class, 'submit']);
            Route::post('/recall', [TimesheetController::class, 'recall']);
            Route::post('/attachments', [TimesheetController::class, 'uploadAttachment'])->middleware('throttle:30,1');
        });
        Route::get('/me/timesheet-approvals', [TimesheetController::class, 'approvals']);
        Route::get('/timesheets/{timesheet}', [TimesheetController::class, 'review']);
        Route::get('/timesheets/{timesheet}/attachments/{day}', [TimesheetController::class, 'attachment'])->whereNumber('day');
        Route::post('/timesheets/{timesheet}/decision', [TimesheetController::class, 'decide']);
        Route::post('/timesheets/{timesheet}/process', [TimesheetController::class, 'process']);
        Route::get('/me/requests', [StaffRequestController::class, 'index']);
        Route::get('/me/procurement-documents', [ProcurementController::class, 'index']);
        Route::post('/me/procurement-documents', [ProcurementController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/me/procurement-documents/{document}', [ProcurementController::class, 'update']);
        Route::patch('/me/procurement-documents/{document}/status', [ProcurementController::class, 'transition']);
        Route::post('/me/requests', [StaffRequestController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/me/requests/approvals', [StaffRequestController::class, 'approvals']);
        Route::post('/requests/{staffRequest}/cancel', [StaffRequestController::class, 'cancel']);
        Route::post('/requests/{staffRequest}/decision', [StaffRequestController::class, 'decide']);
        Route::get('/requests/{staffRequest}/attachment', [StaffRequestController::class, 'attachment']);
        Route::get('/me/personnel-profile', [PersonnelProfileController::class, 'show']);
        Route::put('/me/personnel-profile', [PersonnelProfileController::class, 'save'])->middleware('throttle:60,1');
        Route::post('/me/personnel-profile/documents/{slot}', [PersonnelProfileController::class, 'uploadDocument'])->middleware('throttle:30,1');
        Route::delete('/me/personnel-profile/documents/{slot}', [PersonnelProfileController::class, 'deleteDocument']);
        // The owner or a Master Admin; checked in the controller.
        Route::get('/personnel-profiles/{user}/documents/{slot}', [PersonnelProfileController::class, 'document']);
        Route::get('/me/contracts', [ContractController::class, 'mine']);
        // The owner or a Master Admin; checked in the controller.
        Route::get('/contracts/{contract}/file', [ContractController::class, 'file']);
    });

    // Every staff role: the top-bar notifications and Finance Management in the Personnel Portal.
    Route::middleware('can:use-personnel-portal')->prefix('admin')->group(function (): void {
        Route::get('/notifications', [AdminController::class, 'notifications']);
        Route::get('/teams', [OrganisationController::class, 'myTeams']);
        Route::get('/finance-vouchers', [FinanceVoucherController::class, 'index']);
        Route::post('/finance-vouchers', [FinanceVoucherController::class, 'store']);
        Route::get('/finance-vouchers/{financeVoucher}', [FinanceVoucherController::class, 'show']);
        Route::put('/finance-vouchers/{financeVoucher}', [FinanceVoucherController::class, 'update']);
        Route::patch('/finance-vouchers/{financeVoucher}/workflow', [FinanceVoucherController::class, 'transition']);
        Route::get('/finance-budgets', [FinanceBudgetController::class, 'index']);
        Route::post('/finance-budgets', [FinanceBudgetController::class, 'store']);
        Route::put('/finance-budgets/{financeBudget}', [FinanceBudgetController::class, 'update']);
        Route::patch('/finance-budgets/{financeBudget}/workflow', [FinanceBudgetController::class, 'transition']);
        Route::get('/finance-reports', [FinanceReportController::class, 'index']);
    });

    // Event pages: Master Admins and Event Admins only, matching the website.
    Route::middleware('can:manage-events')->prefix('admin')->group(function (): void {
        Route::match(['get', 'post'], '/check-ins/lookup', [CheckInController::class, 'lookup']);
        Route::post('/check-ins/search', [CheckInController::class, 'search']);
        Route::get('/events', [EventController::class, 'adminIndex']);
        Route::get('/events/{event}/banner', [EventController::class, 'banner'])->middleware('can:view,event');
        Route::post('/events', [EventController::class, 'store']);
        Route::put('/events/{event}', [EventController::class, 'update'])->middleware('can:update,event');
        Route::get('/events/{event}/registrants', [EventController::class, 'registrants'])->middleware('can:view,event');
        Route::put('/events/{event}/registrants/{registration}', [AdminController::class, 'updateRegistrant'])->middleware('can:update,event');
        Route::delete('/events/{event}/registrants/{registration}', [AdminController::class, 'deleteRegistrant'])->middleware('can:update,event');
        Route::post('/events/{event}/check-in-qr', [EventController::class, 'regenerateCheckInQr'])->middleware('can:update,event');
        Route::post('/events/{event}/attendee-import/preview', [AttendeeImportController::class, 'preview'])->middleware(['can:view,event', 'throttle:30,1']);
        Route::post('/events/{event}/attendee-import/apply', [AttendeeImportController::class, 'apply'])->middleware(['can:update,event', 'throttle:10,1']);
        Route::get('/events/{event}/form-builder', [FormBuilderController::class, 'show'])->middleware('can:view,event');
        Route::put('/events/{event}/form-builder', [FormBuilderController::class, 'update'])->middleware('can:update,event');
        Route::patch('/events/{event}/form-builder/publish', [FormBuilderController::class, 'publish'])->middleware('can:update,event');
        Route::patch('/events/{event}/close', [EventController::class, 'close'])->middleware('can:update,event');
        Route::patch('/events/{event}/cancel', [EventController::class, 'cancel'])->middleware('can:update,event');
        Route::delete('/events/{event}', [EventController::class, 'destroy'])->middleware('can:delete,event');
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/reports', [AdminController::class, 'reports']);
        Route::get('/events/{event}/report-attendees', [AdminController::class, 'eventReportAttendees'])->middleware('can:view,event');
        Route::get('/users', [AdminController::class, 'users']);
        Route::get('/check-ins', [AdminController::class, 'checkIns']);
        Route::get('/events/{event}/check-ins', [AdminController::class, 'eventCheckIns'])->middleware('can:view,event');
        Route::get('/events/{event}/offline-guests', [OfflineCheckInController::class, 'guestList'])->middleware(['can:view,event', 'throttle:20,1']);
        Route::post('/events/{event}/offline-check-ins', [OfflineCheckInController::class, 'sync'])->middleware(['can:view,event', 'throttle:60,1']);
        Route::post('/events/{event}/gifts', [GiftController::class, 'give'])->middleware(['can:view,event', 'throttle:120,1']);
        Route::delete('/events/{event}/gifts/{registration}', [GiftController::class, 'undo'])->middleware('can:view,event');
        Route::middleware('can:manage-admin-accounts')->group(function (): void {
            Route::get('/training-courses', [AdminTrainingController::class, 'index']);
            Route::post('/training-courses', [AdminTrainingController::class, 'store']);
            Route::put('/training-courses/{course}', [AdminTrainingController::class, 'update']);
            Route::delete('/training-courses/{course}', [AdminTrainingController::class, 'destroy']);
            Route::put('/training-courses/{course}/assignments', [AdminTrainingController::class, 'assign']);
            Route::get('/compliance-policies', [AdminCompliancePolicyController::class, 'index']);
            Route::post('/compliance-policies', [AdminCompliancePolicyController::class, 'store']);
            Route::put('/compliance-policies/{policy}', [AdminCompliancePolicyController::class, 'update']);
            Route::delete('/compliance-policies/{policy}', [AdminCompliancePolicyController::class, 'destroy']);
            Route::get('/settings', [SystemSettingsController::class, 'show']);
            Route::put('/settings', [SystemSettingsController::class, 'update']);
            Route::get('/contracts', [ContractController::class, 'index']);
            Route::post('/contracts', [ContractController::class, 'store']);
            Route::post('/contracts/{contract}', [ContractController::class, 'update']);
            Route::delete('/contracts/{contract}', [ContractController::class, 'destroy']);
            Route::get('/personnel-profiles/{user}', [PersonnelProfileController::class, 'showFor']);
            Route::get('/admin-accounts', [AdminController::class, 'adminAccounts']);
            Route::get('/activity', [ActivityLogController::class, 'index']);
            Route::get('/activity/export', [ActivityLogController::class, 'export'])->middleware('throttle:10,1');
            Route::post('/admin-accounts', [AdminController::class, 'createAdminAccount']);
            Route::put('/admin-accounts/{user}', [AdminController::class, 'updateAdminAccount']);
            Route::delete('/admin-accounts/{user}', [AdminController::class, 'deleteAdminAccount']);
            Route::put('/admin-accounts/{user}/assignment', [OrganisationController::class, 'assign']);
            Route::get('/organisation', [OrganisationController::class, 'index']);
            Route::post('/teams', [OrganisationController::class, 'storeTeam']);
            Route::put('/teams/{team}', [OrganisationController::class, 'updateTeam']);
            Route::delete('/teams/{team}', [OrganisationController::class, 'destroyTeam']);
            Route::post('/positions', [OrganisationController::class, 'storePosition']);
            Route::put('/positions/{position}', [OrganisationController::class, 'updatePosition']);
            Route::delete('/positions/{position}', [OrganisationController::class, 'destroyPosition']);
        });
    });
});
