<?php

use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ExerciseController;
use App\Http\Controllers\OplController;
use App\Http\Controllers\PersonnelController;
use App\Http\Controllers\PlantSetupController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TrainingController;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

$routes = function () {
    Route::get('/login', [AuthController::class, 'show']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/logout', [AuthController::class, 'logout']);
    Route::get('/healthz', [AuthController::class, 'health']);

    Route::get('/tasks', [TaskController::class, 'index']);

    Route::get('/', [PersonnelController::class, 'index']);
    Route::get('/me', [PersonnelController::class, 'me']);
    Route::get('/employee/{employee}', [PersonnelController::class, 'show']);
    Route::get('/employee/{employee}/chart', [PersonnelController::class, 'chart']);
    Route::get('/employee/{employee}/chart.svg', [PersonnelController::class, 'chart']);

    Route::get('/assess/{employee}', [AssessmentController::class, 'form']);
    Route::post('/assess/{employee}', [AssessmentController::class, 'store']);
    Route::post('/api/scoring/preview', [AssessmentController::class, 'preview']);

    Route::get('/skills', [SkillController::class, 'index']);
    Route::post('/skills/assign', [SkillController::class, 'assign']);
    Route::post('/skills/remove', [SkillController::class, 'remove']);
    Route::get('/my-skills', [SkillController::class, 'mine']);

    Route::get('/exercises', [ExerciseController::class, 'index']);
    Route::get('/exercises/new', [ExerciseController::class, 'create']);
    Route::post('/exercises/save', [ExerciseController::class, 'store']);
    Route::post('/exercises/assign', [ExerciseController::class, 'assign']);
    Route::post('/exercises/active', [ExerciseController::class, 'active']);

    Route::get('/training/{assignment}', [TrainingController::class, 'show']);
    Route::post('/training/{assignment}/submit', [TrainingController::class, 'submit']);

    Route::get('/opl', [OplController::class, 'index']);
    Route::get('/opl/{lesson}', [OplController::class, 'show']);
    Route::post('/admin/opl/save', [OplController::class, 'save']);
    Route::post('/admin/opl/delete', [OplController::class, 'delete']);

    Route::get('/reports', [ReportController::class, 'index']);
    Route::get('/reports/{kind}/download', [ReportController::class, 'download']);

    // Plant Setup (administrators only: every address under /admin is)
    Route::get('/admin', [PlantSetupController::class, 'index']);
    Route::get('/admin/employees', [PlantSetupController::class, 'index']);
    Route::get('/admin/training', [PlantSetupController::class, 'index']);
    Route::post('/admin/departments/save', [PlantSetupController::class, 'saveDepartment']);
    Route::post('/admin/departments/active', [PlantSetupController::class, 'departmentActive']);
    Route::post('/admin/positions/save', [PlantSetupController::class, 'savePosition']);
    Route::post('/admin/positions/delete', [PlantSetupController::class, 'deletePosition']);
    Route::get('/admin/positions/{position}', [PlantSetupController::class, 'position']);
    Route::post('/admin/positions/{position}/requirements', [PlantSetupController::class, 'saveRequirements']);
    Route::get('/admin/people/next-number', [PlantSetupController::class, 'nextNumber']);
    Route::post('/admin/people/save', [PlantSetupController::class, 'savePerson']);
    Route::post('/admin/people/active', [PlantSetupController::class, 'personActive']);
    Route::post('/admin/training/assign', [PlantSetupController::class, 'assignTraining']);
    Route::post('/admin/training/record/status', [PlantSetupController::class, 'trainingStatus']);
    Route::post('/admin/training/course/save', [PlantSetupController::class, 'saveCourse']);
    Route::post('/admin/training/course/delete', [PlantSetupController::class, 'deleteCourse']);

    // IT / System
    Route::get('/admin/system', [SystemController::class, 'index']);
    Route::get('/admin/system/ldap-status', [SystemController::class, 'ldapStatus']);
    Route::post('/admin/system/test-login', [SystemController::class, 'testLogin']);
    Route::get('/admin/system/backup', [SystemController::class, 'backup']);
    Route::post('/admin/system/migrate', [SystemController::class, 'migrate']);
    Route::get('/admin/ldap', fn () => redirect()->to(url('/admin/system')));
    Route::get('/deployment', fn () => redirect()->to(url('/admin/system').'?tab=actions'));
    Route::get('/deployment/backup/db', [SystemController::class, 'backup']);
};

$routes();

// Some proxies forward the folder as part of the address, others remove it: answer both.
if (($base = AppServiceProvider::basePath()) !== '') {
    Route::prefix($base)->group($routes);
}

// Unknown addresses still go through the sign-in and role check before the "not found" page.
Route::fallback(fn () => abort(404));
