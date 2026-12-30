<?php
use App\Http\Controllers\MealController;
use App\Http\Controllers\ExpenseAllocationController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MessController;
use App\Http\Middleware\EnsureManager;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\JoinRequestController;
use App\Http\Controllers\EmergencyAlertController;
use App\Http\Controllers\DutyRotationController;
use App\Http\Controllers\DutyTradeRequestController;
use App\Http\Controllers\TaskAssignmentController;
use App\Http\Controllers\TaskTypeController;
use App\Http\Middleware\EnsureActiveMembership;
use App\Http\Middleware\EnsureManagerOrRoomLeader;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\HouseRuleController;
use App\Http\Controllers\SharedItemController;
use App\Http\Controllers\WarningController;
use App\Http\Controllers\FacilityController;
use App\Http\Controllers\ViolationController;
use App\Http\Controllers\MoveOutController;
use App\Http\Controllers\RepairTicketController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\MealRateController;
use App\Http\Controllers\DepositController;
use App\Http\Controllers\StatementController;
use App\Http\Controllers\SystemAdminController;
use App\Http\Middleware\EnsureSystemAdmin;



Route::get('/', fn () => redirect()->route('dashboard'));

// Pages for visitors who are NOT logged in
Route::middleware('guest')->group(function () {
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});

// Pages only for logged-in users
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Global System Admin (platform-level)
    Route::middleware(EnsureSystemAdmin::class)->group(function () {
        Route::get('/admin', [SystemAdminController::class, 'index'])->name('admin.dashboard');
        Route::post('/admin/messes', [SystemAdminController::class, 'storeMess'])->name('admin.messes.store');
        Route::post('/admin/messes/{mess}/manager', [SystemAdminController::class, 'assignManager'])->name('admin.messes.assign-manager');

        // Legacy mess-creation URLs are now restricted exclusively to Global System Admin
        Route::get('/messes/create', [MessController::class, 'create'])->name('messes.create');
        Route::post('/messes', [MessController::class, 'store'])->name('messes.store');
    });

    // F1 Join requests - visitor side (Fardin)
    Route::get('/messes', [JoinRequestController::class, 'search'])->name('messes.search');
    Route::post('/messes/{mess}/join', [JoinRequestController::class, 'store'])->name('join.store');

    // F14 Emergency announcements - all members (Labonno)
    Route::get('/alerts', [EmergencyAlertController::class, 'index'])->name('alerts.index');
    Route::post('/alerts/{alert}/acknowledge', [EmergencyAlertController::class, 'acknowledge'])->name('alerts.acknowledge');

    // F20 Notice board - all members (Labonno). 'archive' is declared before '{notice}' on purpose.
    Route::get('/notices', [NoticeController::class, 'index'])->name('notices.index');
    Route::get('/notices/archive', [NoticeController::class, 'archive'])->name('notices.archive');
    Route::get('/notices/{notice}', [NoticeController::class, 'show'])->name('notices.show');

    // F8 Room roster (Fardin) - manager only
    Route::middleware(EnsureManager::class)->group(function () {
        Route::get('/rooms', [RoomController::class, 'index'])->name('rooms.index');
        Route::post('/rooms', [RoomController::class, 'store'])->name('rooms.store');
        Route::get('/rooms/{room}/edit', [RoomController::class, 'edit'])->name('rooms.edit');
        Route::put('/rooms/{room}', [RoomController::class, 'update'])->name('rooms.update');
        Route::post('/rooms/assign', [RoomController::class, 'assignMember'])->name('rooms.assign');
        Route::post('/rooms/transfer-manager', [RoomController::class, 'transferManager'])->name('rooms.transfer-manager');
        Route::post('/rooms/{room}/leader', [RoomController::class, 'setLeader'])->name('rooms.leader');

        // F14 Emergency announcements - manager side (Labonno)
        Route::post('/alerts', [EmergencyAlertController::class, 'store'])->name('alerts.store');
        Route::get('/alerts/{alert}', [EmergencyAlertController::class, 'show'])->name('alerts.show');
        Route::post('/alerts/{alert}/resolve', [EmergencyAlertController::class, 'resolve'])->name('alerts.resolve');

        // F20 Notice board - manager side (Labonno)
        Route::post('/notices', [NoticeController::class, 'store'])->name('notices.store');
        Route::get('/notices/{notice}/edit', [NoticeController::class, 'edit'])->name('notices.edit');
        Route::put('/notices/{notice}', [NoticeController::class, 'update'])->name('notices.update');
        Route::delete('/notices/{notice}', [NoticeController::class, 'destroy'])->name('notices.destroy');
        Route::post('/notices/{notice}/pin', [NoticeController::class, 'togglePin'])->name('notices.pin');

        // F1 Join requests - manager side (Fardin)
        Route::get('/join-requests', [JoinRequestController::class, 'index'])->name('join.index');
        Route::post('/join-requests/{joinRequest}/approve', [JoinRequestController::class, 'approve'])->name('join.approve');
        Route::post('/join-requests/{joinRequest}/reject', [JoinRequestController::class, 'reject'])->name('join.reject');
    });

    // F9 Household task assignment (Raziur)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/tasks', [TaskAssignmentController::class, 'index'])->name('tasks.index');
        Route::post('/tasks/{taskAssignment}/progress', [TaskAssignmentController::class, 'updateProgress'])->name('tasks.progress');
    });

    Route::middleware(EnsureManagerOrRoomLeader::class)->group(function () {
        Route::post('/tasks', [TaskAssignmentController::class, 'store'])->name('tasks.store');
        Route::post('/tasks/{taskAssignment}/verify', [TaskAssignmentController::class, 'verify'])->name('tasks.verify');
        Route::post('/tasks/{taskAssignment}/missed', [TaskAssignmentController::class, 'markMissed'])->name('tasks.missed');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::get('/task-types', [TaskTypeController::class, 'index'])->name('task-types.index');
        Route::post('/task-types', [TaskTypeController::class, 'store'])->name('task-types.store');
        Route::put('/task-types/{taskType}', [TaskTypeController::class, 'update'])->name('task-types.update');
        Route::post('/task-types/{taskType}/toggle', [TaskTypeController::class, 'toggle'])->name('task-types.toggle');
    });

    // F10 Task tracking and duty exchange (Raziur)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/duty-trades', [DutyTradeRequestController::class, 'index'])->name('duty-trades.index');
        Route::post('/duty-trades', [DutyTradeRequestController::class, 'store'])->name('duty-trades.store');
        Route::post('/duty-trades/{dutyTradeRequest}/accept', [DutyTradeRequestController::class, 'accept'])->name('duty-trades.accept');
        Route::post('/duty-trades/{dutyTradeRequest}/reject', [DutyTradeRequestController::class, 'reject'])->name('duty-trades.reject');
        Route::post('/duty-trades/{dutyTradeRequest}/cancel', [DutyTradeRequestController::class, 'cancel'])->name('duty-trades.cancel');
    });

    Route::middleware(EnsureManagerOrRoomLeader::class)->group(function () {
        Route::post('/duty-trades/{dutyTradeRequest}/approve', [DutyTradeRequestController::class, 'approve'])->name('duty-trades.approve');
    });

    // F11 Recurring duty rotation (Raziur)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/duty-rotations', [DutyRotationController::class, 'index'])->name('duty-rotations.index');
    });

    Route::middleware(EnsureManagerOrRoomLeader::class)->group(function () {
        Route::post('/duty-rotations', [DutyRotationController::class, 'store'])->name('duty-rotations.store');
        Route::put('/duty-rotations/{dutyRotation}', [DutyRotationController::class, 'update'])->name('duty-rotations.update');
        Route::post('/duty-rotations/{dutyRotation}/toggle', [DutyRotationController::class, 'toggle'])->name('duty-rotations.toggle');
        Route::post('/duty-rotations/{dutyRotation}/generate', [DutyRotationController::class, 'generateNext'])->name('duty-rotations.generate');
    });
 
    // F5 Daily meal on/off and guest meals (Prithu)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/meals', [MealController::class, 'index'])->name('meals.index');
        Route::post('/meals/toggle', [MealController::class, 'toggle'])->name('meals.toggle');
        Route::post('/meals/guest', [MealController::class, 'storeGuest'])->name('meals.guest.store');
        Route::post('/meals/guest/{guestMeal}/cancel', [MealController::class, 'cancelGuest'])->name('meals.guest.cancel');
    });


    // F15 Shared item borrowing (Labonno)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/items', [SharedItemController::class, 'index'])->name('items.index');
        Route::post('/items/{sharedItem}/borrow', [SharedItemController::class, 'borrow'])->name('items.borrow');
        Route::post('/borrow-records/{borrowRecord}/return', [SharedItemController::class, 'returnItem'])->name('items.return');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/items', [SharedItemController::class, 'store'])->name('items.store');
        Route::post('/items/{sharedItem}/condition', [SharedItemController::class, 'updateCondition'])->name('items.condition');
    });

    // F12 House rule violation and fine assessment (Raziur)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/violations', [ViolationController::class, 'index'])->name('violations.index');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::get('/house-rules', [HouseRuleController::class, 'index'])->name('house-rules.index');
        Route::post('/house-rules', [HouseRuleController::class, 'store'])->name('house-rules.store');
        Route::put('/house-rules/{houseRule}', [HouseRuleController::class, 'update'])->name('house-rules.update');
        Route::post('/house-rules/{houseRule}/toggle', [HouseRuleController::class, 'toggle'])->name('house-rules.toggle');

        Route::post('/violations', [ViolationController::class, 'store'])->name('violations.store');
        Route::post('/violations/{violation}/apply-fine', [ViolationController::class, 'applyFine'])->name('violations.apply-fine');
        Route::post('/violations/{violation}/reverse', [ViolationController::class, 'reverse'])->name('violations.reverse');
    });

    // F17 Complaint registry (Fardin)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/complaints', [ComplaintController::class, 'index'])->name('complaints.index');
        Route::post('/complaints', [ComplaintController::class, 'store'])->name('complaints.store');
        Route::post('/complaints/{complaint}/withdraw', [ComplaintController::class, 'withdraw'])->name('complaints.withdraw');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/complaints/{complaint}/respond', [ComplaintController::class, 'respond'])->name('complaints.respond');
    });

    // F19 Maintenance and repair requests (Fardin)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/maintenance', [RepairTicketController::class, 'index'])->name('maintenance.index');
        Route::post('/maintenance', [RepairTicketController::class, 'store'])->name('maintenance.store');
        Route::get('/maintenance/{repairTicket}', [RepairTicketController::class, 'show'])->name('maintenance.show');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/maintenance/{repairTicket}/status', [RepairTicketController::class, 'updateStatus'])->name('maintenance.status');
    });

    // F18 Move-out clearance (Fardin)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/move-outs', [MoveOutController::class, 'index'])->name('move-outs.index');
        Route::post('/move-outs', [MoveOutController::class, 'store'])->name('move-outs.store');
        Route::post('/move-outs/{moveOutRequest}/cancel', [MoveOutController::class, 'cancel'])->name('move-outs.cancel');
    });

    // No membership middleware: a resident can still open their statement after leaving
    Route::get('/move-outs/{moveOutRequest}', [MoveOutController::class, 'show'])->name('move-outs.show');

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/move-outs/{moveOutRequest}/settle', [MoveOutController::class, 'settle'])->name('move-outs.settle');
        Route::post('/move-outs/{moveOutRequest}/complete', [MoveOutController::class, 'complete'])->name('move-outs.complete');
    });

    // F13 Warnings and strikes (Labonno)
    Route::get('/warnings', [WarningController::class, 'index'])
        ->middleware(EnsureActiveMembership::class)->name('warnings.index');

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/warnings', [WarningController::class, 'store'])->name('warnings.store');
        Route::get('/warnings/members/{membership}', [WarningController::class, 'show'])->name('warnings.show');
        Route::post('/warnings/{warning}/strike', [WarningController::class, 'toggleStrike'])->name('warnings.strike');
    });

    // F16 Facility slot booking (Labonno)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/facilities', [FacilityController::class, 'index'])->name('facilities.index');
        Route::get('/facilities/{facility}', [FacilityController::class, 'show'])->name('facilities.show');
        Route::post('/facilities/{facility}/book', [FacilityController::class, 'book'])->name('facilities.book');
        Route::post('/slot-bookings/{slotBooking}/cancel', [FacilityController::class, 'cancel'])->name('bookings.cancel');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/facilities', [FacilityController::class, 'store'])->name('facilities.store');
        Route::post('/facilities/{facility}/toggle', [FacilityController::class, 'toggle'])->name('facilities.toggle');
    });

    // F2 Utility and bazar expenses (Prithu)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
        Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/expenses/{expense}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve');
        Route::post('/expenses/{expense}/reject', [ExpenseController::class, 'reject'])->name('expenses.reject');
        Route::post('/expenses/{expense}/reimburse', [ExpenseController::class, 'reimburse'])->name('expenses.reimburse');
    });

    // F6 Expense splitting and allocation (Raziur)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/expense-allocations', [ExpenseAllocationController::class, 'index'])->name('expense-allocations.index');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/expense-allocations/preview', [ExpenseAllocationController::class, 'preview'])->name('expense-allocations.preview');
        Route::post('/expense-allocations/confirm', [ExpenseAllocationController::class, 'confirm'])->name('expense-allocations.confirm');
    });

    // F7 Dynamic meal rate (Prithu)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/meal-rate', [MealRateController::class, 'index'])->name('meal-rate.index');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/meal-rate/recalculate', [MealRateController::class, 'recalculate'])->name('meal-rate.recalculate');
    });

    // F3 Deposit fund tracking (Prithu)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/deposits', [DepositController::class, 'index'])->name('deposits.index');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/deposits', [DepositController::class, 'store'])->name('deposits.store');
    });

    // F4 Individual balance calculation (Prithu)
    Route::middleware(EnsureActiveMembership::class)->group(function () {
        Route::get('/statements', [StatementController::class, 'index'])->name('statements.index');
    });

    Route::middleware(EnsureManager::class)->group(function () {
        Route::post('/statements/payments', [StatementController::class, 'storePayment'])->name('statements.payments.store');
        Route::post('/statements/post-charges', [StatementController::class, 'postCharges'])->name('statements.post-charges');
    });
});
 
