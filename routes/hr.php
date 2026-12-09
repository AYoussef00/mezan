<?php

use App\Http\Controllers\Hr\DownloadEmployeeDocumentController;
use App\Http\Controllers\Hr\PrintPayslipController;
use Illuminate\Support\Facades\Route;

/*
| Bounded HR module routes. Included from the company-scoped group in web.php.
| Pages self-gate on Company::usesHr(); section middleware maps hr.* → Section::Hr.
*/

Route::livewire('hr', 'pages::hr.index')->name('hr.index');
Route::livewire('hr/employees', 'pages::hr.employees.index')->name('hr.employees.index');
Route::livewire('hr/employees/{profile}', 'pages::hr.employees.show')->name('hr.employees.show');
Route::get('hr/documents/{document}/download', DownloadEmployeeDocumentController::class)->name('hr.documents.download');
Route::livewire('hr/departments', 'pages::hr.departments.index')->name('hr.departments.index');
Route::livewire('hr/contracts', 'pages::hr.contracts.index')->name('hr.contracts.index');
Route::livewire('hr/leave/policies', 'pages::hr.leave.policies')->name('hr.leave.policies');
Route::livewire('hr/leave/requests', 'pages::hr.leave.requests')->name('hr.leave.requests');
Route::livewire('hr/attendance', 'pages::hr.attendance.index')->name('hr.attendance.index');
Route::livewire('hr/custody/items', 'pages::hr.custody.items')->name('hr.custody.items');
Route::livewire('hr/custody/assignments', 'pages::hr.custody.assignments')->name('hr.custody.assignments');
Route::livewire('hr/payroll', 'pages::hr.payroll.index')->name('hr.payroll.index');
Route::livewire('hr/payroll/{hrPayRun}', 'pages::hr.payroll.show')->name('hr.payroll.show');
Route::get('hr/payslips/{hrPayRunLine}', PrintPayslipController::class)->name('hr.payslips.print');
