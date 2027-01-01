<?php

use App\Http\Controllers\AccrualController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\ApprovalOptionController;
use App\Http\Controllers\ApprovalRuleController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CabinetApprovalController;
use App\Http\Controllers\CabinetChangeController;
use App\Http\Controllers\CabinetController;
use App\Http\Controllers\CashController;
use App\Http\Controllers\ChangeAnswerController;
use App\Http\Controllers\ChangeController;
use App\Http\Controllers\ChangeDaysController;
use App\Http\Controllers\ChangeLineController;
use App\Http\Controllers\CheckController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\ControlController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DayOffController;
use App\Http\Controllers\DealController;
use App\Http\Controllers\DrawingController;
use App\Http\Controllers\DrawingLineController;
use App\Http\Controllers\DrawingTableController;
use App\Http\Controllers\EstimateController;
use App\Http\Controllers\EstimateLineController;
use App\Http\Controllers\EstimateUpdateController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\GapController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\MontageController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\OutsideController;
use App\Http\Controllers\PanelController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PayListController;
use App\Http\Controllers\PerformerController;
use App\Http\Controllers\PreparationController;
use App\Http\Controllers\PreparationTemplateController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\ReserveController;
use App\Http\Controllers\SalaryController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\ScheduleTableController;
use App\Http\Controllers\ScheduleTaskController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SummaryController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TenderController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VisitController;
use App\Support\Control\Cabinet;
use App\Support\Control\Panel;
use App\Support\Drawing\Gap;
use App\Support\Supply\Items;
use Illuminate\Support\Facades\Route;

Route::pattern('id', '[0-9]{1,15}');
Route::pattern('line', '[0-9]{1,15}');
Route::pattern('request', '[0-9]{1,15}');
Route::pattern('receipt', '[0-9]{1,15}');
Route::pattern('report', '[0-9]{1,15}');
Route::pattern('project', '[0-9]{1,15}');
Route::pattern('number', '[0-9]{1,9}');
Route::pattern('item', Items::REF);
Route::pattern('ref', Gap::REF);

Route::middleware('guest')->group(function () {
    Route::get('qurasdirma', [AuthController::class, 'setup'])->name('setup');
    Route::post('qurasdirma', [AuthController::class, 'finishSetup']);
    Route::get('giris', [AuthController::class, 'form'])->name('login');
    Route::post('giris', [AuthController::class, 'login'])->middleware('throttle:60,1');
});

Route::middleware('auth')->group(function () {
    Route::post('cixis', [AuthController::class, 'logout'])->name('logout');
    Route::get('parol', [AuthController::class, 'password'])->name('password');
    Route::post('parol', [AuthController::class, 'savePassword'])->name('password.save');
    Route::get('telimat/{name?}', [GuideController::class, 'show'])->name('guide');
    Route::get('telimat/{name}/pdf', [GuideController::class, 'pdf'])->name('guide.pdf');
    Route::get('telimat/{name}/sekil/{number}', [GuideController::class, 'picture'])->where('number', '[1-9][0-9]?')->name('guide.picture');

    Route::get('/', [ProjectController::class, 'index'])->name('home');
    Route::get('layihe/{id}', [ProjectController::class, 'show'])->name('projects.show');

    // Panel
    // The reports. Each has a right of its own.
    Route::get('yekun-hesabatlar', [SummaryController::class, 'index'])->middleware('can:see-summary')->name('summary');
    foreach (SummaryController::REPORTS as $address => [, $right, , $name]) {
        Route::middleware("can:{$right}")->group(function () use ($address, $name) {
            Route::get("yekun-hesabatlar/{$address}", [SummaryController::class, 'show'])->defaults('report', $address)->name("summary.{$name}");
        });
    }
    Route::whereIn('report', array_keys(SummaryController::REPORTS))->group(function () {
        Route::get('yekun-hesabatlar/{report}/excel', [SummaryController::class, 'excel'])->name('summary.excel');
        Route::get('yekun-hesabatlar/{report}/cap', [SummaryController::class, 'print'])->name('summary.print');
    });

    Route::get('layihe/{id}/netice', [SummaryController::class, 'result'])->middleware('can:see-costs')->name('projects.result');

    Route::middleware('can:direct')->group(function () {
        Route::get('panel', [PanelController::class, 'index'])->name('panel');
        Route::get('panel/{project}/{figure}', [PanelController::class, 'show'])->whereIn('figure', Panel::PAGES)->name('panel.show');
    });

    // Search, with words or by voice
    Route::middleware('can:search')->group(function () {
        Route::get('axtaris', [SearchController::class, 'index'])->name('search');
        Route::post('axtaris/ses', [SearchController::class, 'voice'])->middleware('throttle:20,1')->name('search.voice');
    });

    // Voice assistant
    Route::middleware('can:use-assistant')->group(function () {
        Route::get('komekci', [AssistantController::class, 'index'])->name('assistant');
        Route::post('komekci', [AssistantController::class, 'store'])->name('assistant.store');
        Route::get('komekci/fayl', [AssistantController::class, 'program'])->name('assistant.program');
        Route::delete('komekci/{id}', [AssistantController::class, 'drop'])->name('assistant.drop');
    });

    // Tasks, notifications, control over who has to do what
    Route::middleware('can:see-tasks')->group(function () {
        Route::get('tapsiriqlar', [TaskController::class, 'index'])->name('tasks');
        Route::get('tapsiriq/{id}', [TaskController::class, 'show'])->name('tasks.show');
        Route::post('tapsiriq/{id}', [TaskController::class, 'move'])->name('tasks.move');
        // The name puts it under «Tapşırıqlar» in the menu.
        Route::get('balim', [ControlController::class, 'mine'])->name('tasks.score');
    });
    Route::middleware('can:see-notices')->group(function () {
        Route::get('bildirisler', [NoticeController::class, 'index'])->name('notices');
        Route::post('bildirisler', [NoticeController::class, 'readAll'])->name('notices.read');
        Route::get('bildiris/{notice}', [NoticeController::class, 'open'])->whereUuid('notice')->name('notices.open');
    });
    Route::middleware('can:edit-tasks')->group(function () {
        Route::get('tapsiriq/yeni', [TaskController::class, 'choose'])->name('tasks.choose');
        Route::get('layihe/{id}/tapsiriq/yeni', [TaskController::class, 'create'])->name('tasks.create');
        Route::post('layihe/{id}/tapsiriq/yeni', [TaskController::class, 'store']);
        Route::get('tapsiriq/{id}/duzelis', [TaskController::class, 'edit'])->name('tasks.edit');
        Route::put('tapsiriq/{id}/duzelis', [TaskController::class, 'update']);
        Route::post('tapsiriq/{id}/ac', [TaskController::class, 'reopen'])->name('tasks.reopen');
        Route::post('tapsiriq/{id}/legv', [TaskController::class, 'cancel'])->name('tasks.cancel');
        // Above the pages of the staff: emekdaslar/{user} would take this address for itself.
        Route::get('emekdaslar/nezaret', [ControlController::class, 'index'])->name('control');
        Route::get('emekdaslar/nezaret/{id}', [ControlController::class, 'show'])->name('control.show');
    });

    // What a customer sees
    Route::middleware('can:see-cabinet')->group(function () {
        Route::get('kabinet', [CabinetController::class, 'index'])->name('cabinet');
        Route::get('kabinet/{id}', [CabinetController::class, 'show'])->name('cabinet.show');
        Route::get('kabinet/{id}/tesdiqler', [CabinetApprovalController::class, 'index'])->name('cabinet.approvals');
        Route::get('kabinet/{id}/tesdiq/{line}', [CabinetApprovalController::class, 'show'])->name('cabinet.approval');
        // Whether this person of the customer may answer is checked there.
        Route::post('kabinet/{id}/tesdiq/{line}', [CabinetApprovalController::class, 'answer']);
        // The number is that of the sheet: one change may be sent several times.
        Route::get('kabinet/{id}/deyisiklik/{line}', [CabinetChangeController::class, 'show'])->name('cabinet.change');
        Route::post('kabinet/{id}/deyisiklik/{line}', [CabinetChangeController::class, 'answer']);
    });
    foreach (Cabinet::PAGES as $section => $name) {
        Route::get("kabinet/{id}/{$section}", [CabinetController::class, 'section'])->defaults('section', $section)->middleware('can:see-cabinet')->name($name);
    }
    Route::get('kabinet/{id}/fayllar', [CabinetController::class, 'files'])->middleware('can:edit-projects')->name('cabinet.files');
    // In which project he may do it is checked there: the director only where there is no manager.
    Route::middleware('can:edit-cabinet')->group(function () {
        Route::post('kabinet/{id}/bolmeler', [CabinetController::class, 'sections'])->name('cabinet.sections');
        Route::post('kabinet/{id}/hesabat', [CabinetController::class, 'shown'])->name('cabinet.shown');
        Route::post('kabinet/{id}/hesabat/{line}', [ReportController::class, 'note'])->name('cabinet.note');
        Route::post('kabinet/{id}/foto', [CabinetController::class, 'choose'])->name('cabinet.photos');
        Route::post('kabinet/{id}/sened', [CabinetController::class, 'upload'])->name('cabinet.upload');
        Route::post('kabinet/{id}/sened/{line}', [CabinetController::class, 'open'])->name('cabinet.open');
        Route::delete('kabinet/{id}/sened/{line}', [CabinetController::class, 'drop'])->name('cabinet.drop');
    });

    // People
    Route::middleware('can:manage-users')->group(function () {
        Route::get('emekdaslar', [UserController::class, 'index'])->name('users');
        Route::get('emekdaslar/yeni', [UserController::class, 'create'])->name('users.create');
        Route::post('emekdaslar', [UserController::class, 'store'])->name('users.store');
        Route::middleware('can:edit-user,user')->group(function () {
            Route::get('emekdaslar/{user}', [UserController::class, 'edit'])->name('users.edit');
            Route::put('emekdaslar/{user}', [UserController::class, 'update'])->name('users.update');
            Route::post('emekdaslar/{user}/parol', [UserController::class, 'reset'])->name('users.reset');
        });
    });

    // Customers, projects, buildings
    Route::middleware('can:edit-projects')->group(function () {
        Route::get('sifarisciler', [CustomerController::class, 'index'])->name('customers');
        Route::get('sifarisciler/yeni', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('sifarisciler', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('sifarisciler/{customer}', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('sifarisciler/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::get('layihe/yeni', [ProjectController::class, 'create'])->name('projects.create');
        Route::post('layihe', [ProjectController::class, 'store'])->name('projects.store');
        Route::get('layihe/{id}/duzelis', [ProjectController::class, 'edit'])->name('projects.edit');
        Route::put('layihe/{id}', [ProjectController::class, 'update'])->name('projects.update');
        Route::get('layihe/{id}/tehvil', [ProjectController::class, 'finish'])->name('projects.finish');
        Route::post('layihe/{id}/tehvil', [ProjectController::class, 'handOver']);
        Route::post('layihe/{id}/tehvil/geri', [ProjectController::class, 'takeBack'])->name('projects.unhand');
        Route::post('layihe/{id}/bagla', [ProjectController::class, 'close'])->name('projects.close');
        Route::post('layihe/{id}/ac', [ProjectController::class, 'reopen'])->name('projects.reopen');
        Route::get('layihe/{id}/bina', [ProjectController::class, 'createSite'])->name('sites.create');
        Route::post('layihe/{id}/bina', [ProjectController::class, 'storeSite'])->name('sites.store');
        Route::get('layihe/{id}/bina/{line}', [ProjectController::class, 'editSite'])->name('sites.edit');
        Route::put('layihe/{id}/bina/{line}', [ProjectController::class, 'updateSite']);
    });

    // Tenders, offers, contracts
    Route::middleware('can:see-tenders')->group(function () {
        Route::get('tenderler', [TenderController::class, 'index'])->name('tenders');
        Route::get('tender/{id}', [TenderController::class, 'show'])->name('tenders.show');
        Route::post('tender/{id}/fayl', [TenderController::class, 'attach'])->name('tenders.attach');
        Route::delete('tender/{id}/fayl/{line}', [TenderController::class, 'detach'])->name('tenders.detach');
        Route::get('teklif/{id}', [OfferController::class, 'show'])->name('offers.show');
        Route::get('teklif/{id}/excel', [OfferController::class, 'excel'])->name('offers.excel');
        Route::get('teklif/{id}/cap', [OfferController::class, 'print'])->name('offers.print');
    });
    Route::middleware('can:edit-projects')->group(function () {
        Route::get('tender/yeni', [TenderController::class, 'create'])->name('tenders.create');
        Route::post('tender/yeni', [TenderController::class, 'store']);
        Route::get('tender/{id}/duzelis', [TenderController::class, 'edit'])->name('tenders.edit');
        Route::put('tender/{id}/duzelis', [TenderController::class, 'update']);
        Route::get('tender/{id}/netice', [TenderController::class, 'outcome'])->name('tenders.outcome');
        Route::post('tender/{id}/netice', [TenderController::class, 'decide']);
        Route::post('tender/{id}/ac', [TenderController::class, 'reopen'])->name('tenders.reopen');
        Route::post('teklif/{id}/teqdim', [OfferController::class, 'submit'])->name('offers.submit');
        Route::post('teklif/{id}/teqdim/geri', [OfferController::class, 'takeBack'])->name('offers.takeback');
        Route::get('layihe/{id}/muqavile/yeni', [ContractController::class, 'create'])->name('contracts.create');
        Route::post('layihe/{id}/muqavile/yeni', [ContractController::class, 'store']);
        Route::get('layihe/{id}/muqavile/duzelis', [ContractController::class, 'edit'])->name('contracts.edit');
        Route::put('layihe/{id}/muqavile/duzelis', [ContractController::class, 'update']);
        Route::post('layihe/{id}/muqavile/fayl', [ContractController::class, 'attach'])->name('contracts.attach');
        Route::post('layihe/{id}/muqavile/fayl/{line}', [ContractController::class, 'detach'])->name('contracts.detach');
    });
    Route::middleware('can:edit-offers')->group(function () {
        Route::post('tender/{id}/teklif', [OfferController::class, 'start'])->name('offers.start');
        Route::post('teklif/{id}', [OfferController::class, 'save'])->name('offers.save');
        Route::delete('teklif/{id}', [OfferController::class, 'destroy'])->name('offers.drop');
    });
    Route::middleware('can:direct')->group(function () {
        Route::post('teklif/{id}/tesdiq', [OfferController::class, 'approve'])->name('offers.approve');
        Route::post('teklif/{id}/geri', [OfferController::class, 'sendBack'])->name('offers.back');
    });
    Route::get('layihe/{id}/muqavile', [ContractController::class, 'show'])->middleware('can:see-contracts')->name('contracts.show');

    // Changes of a contract
    Route::middleware('can:see-changes')->group(function () {
        Route::get('layihe/{id}/deyisiklikler', [ChangeController::class, 'index'])->name('changes');
        Route::get('deyisiklik/{id}', [ChangeController::class, 'show'])->name('changes.show');
        Route::get('deyisiklik/{id}/cap', [ChangeController::class, 'print'])->middleware('can:see-sale')->name('changes.print');
    });
    // Whose request it is, and in which state, is checked there.
    Route::middleware('can:ask-changes')->group(function () {
        Route::get('layihe/{id}/deyisiklik/yeni', [ChangeController::class, 'create'])->name('changes.create');
        Route::post('layihe/{id}/deyisiklik/yeni', [ChangeController::class, 'store']);
        Route::get('deyisiklik/{id}/duzelis', [ChangeController::class, 'edit'])->name('changes.edit');
        Route::put('deyisiklik/{id}/duzelis', [ChangeController::class, 'update']);
        Route::post('deyisiklik/{id}/fayl', [ChangeController::class, 'attach'])->name('changes.files');
        Route::delete('deyisiklik/{id}/fayl/{line}', [ChangeController::class, 'detach'])->name('changes.file.drop');
        Route::post('deyisiklik/{id}/geri-gotur', [ChangeController::class, 'withdraw'])->name('changes.withdraw');
    });
    Route::middleware('can:count-changes')->group(function () {
        Route::get('deyisiklik/{id}/setir', [ChangeLineController::class, 'create'])->name('changes.line');
        Route::post('deyisiklik/{id}/setir', [ChangeLineController::class, 'store']);
        Route::delete('deyisiklik/{id}/setir/{line}', [ChangeLineController::class, 'destroy'])->name('changes.line.drop');
        Route::post('deyisiklik/{id}/mebleg', [ChangeLineController::class, 'amount'])->name('changes.amount');
        Route::post('deyisiklik/{id}/artiq', [ChangeLineController::class, 'surplus'])->name('changes.surplus');
        Route::post('deyisiklik/{id}/hazir', [ChangeLineController::class, 'ready'])->name('changes.ready');
    });
    Route::middleware('can:edit-schedule')->group(function () {
        Route::get('deyisiklik/{id}/muddet', [ChangeDaysController::class, 'edit'])->name('changes.days');
        Route::post('deyisiklik/{id}/muddet', [ChangeDaysController::class, 'update']);
    });
    Route::middleware('can:edit-projects')->group(function () {
        Route::post('deyisiklik/{id}/rehbere', [ChangeAnswerController::class, 'forward'])->name('changes.forward');
        Route::post('deyisiklik/{id}/geri', [ChangeAnswerController::class, 'giveBack'])->name('changes.back');
        Route::post('deyisiklik/{id}/kagiz', [ChangeAnswerController::class, 'paper'])->name('changes.paper');
        Route::post('deyisiklik/{id}/kagiz/fayl/{line}/sil', [ChangeAnswerController::class, 'detach'])->name('changes.paper.drop');
        Route::post('deyisiklik/{id}/fayl/{line}/gizlet', [ChangeAnswerController::class, 'hide'])->name('changes.file.hide');
    });
    Route::middleware('can:direct')->group(function () {
        Route::get('deyisiklik/{id}/gonder', [ChangeAnswerController::class, 'create'])->name('changes.send');
        Route::post('deyisiklik/{id}/gonder', [ChangeAnswerController::class, 'send']);
        Route::post('deyisiklik/{id}/tesdiq', [ChangeAnswerController::class, 'approve'])->name('changes.approve');
        Route::post('deyisiklik/{id}/redd', [ChangeAnswerController::class, 'refuse'])->name('changes.refuse');
    });

    // Drawings and how they differ from the estimate
    Route::middleware('can:check-drawings')->group(function () {
        Route::get('layihe/{id}/yoxlama', [CheckController::class, 'index'])->name('check');
        Route::get('layihe/{id}/cizgiler', [DrawingController::class, 'index'])->name('drawings');
        Route::post('layihe/{id}/cizgiler', [DrawingController::class, 'store']);
        Route::get('cizgi/{id}', [DrawingController::class, 'show'])->name('drawings.show');
        Route::delete('cizgi/{id}', [DrawingController::class, 'destroy'])->name('drawings.drop');
        Route::get('cizgi/{id}/duzelis', [DrawingController::class, 'edit'])->name('drawings.edit');
        Route::put('cizgi/{id}/duzelis', [DrawingController::class, 'update']);
        Route::post('cizgi/{id}/yoxlanildi', [DrawingController::class, 'read'])->name('drawings.read');
        Route::get('cizgi/{id}/yeni-versiya', [DrawingController::class, 'renew'])->name('drawings.renew');
        Route::post('cizgi/{id}/yeni-versiya', [DrawingController::class, 'storeVersion']);
        Route::get('cizgi/{id}/hecm', [DrawingLineController::class, 'create'])->name('drawings.line');
        Route::post('cizgi/{id}/hecm', [DrawingLineController::class, 'store']);
        Route::get('cizgi/{id}/hecm/{line}', [DrawingLineController::class, 'edit'])->name('drawings.line.edit');
        Route::put('cizgi/{id}/hecm/{line}', [DrawingLineController::class, 'update']);
        Route::delete('cizgi/{id}/hecm/{line}', [DrawingLineController::class, 'destroy']);
        Route::post('cizgi/{id}/hecm/{line}/ayir', [DrawingLineController::class, 'part'])->name('drawings.line.part');
        Route::get('cizgi/{id}/cedvel', [DrawingTableController::class, 'create'])->name('drawings.table');
        Route::post('cizgi/{id}/cedvel', [DrawingTableController::class, 'store']);
        Route::get('cizgi/{id}/cedvel/excel', [DrawingTableController::class, 'excel'])->name('drawings.table.excel');
        Route::get('layihe/{id}/ferq/{ref}', [GapController::class, 'show'])->name('gaps.show');
        Route::post('layihe/{id}/ferq/{ref}', [GapController::class, 'decide']);
        Route::post('layihe/{id}/ferq/{ref}/vahid', [GapController::class, 'convert'])->name('gaps.convert');
        Route::get('layihe/{id}/ferq/{ref}/movqe', [GapController::class, 'pick'])->name('gaps.link');
        Route::post('layihe/{id}/ferq/{ref}/movqe', [GapController::class, 'link']);
    });

    // Preparations and visits to the site
    Route::middleware('can:see-preparations')->group(function () {
        Route::get('layihe/{id}/hazirliq', [PreparationController::class, 'index'])->name('preparations');
        Route::get('hazirliq/{id}', [PreparationController::class, 'show'])->name('preparations.show');
        // Whether it is the person who answers for this work is checked there.
        Route::post('hazirliq/{id}', [PreparationController::class, 'move'])->name('preparations.move');
        Route::post('hazirliq/{id}/fayl', [PreparationController::class, 'attach'])->name('preparations.attach');
        Route::delete('hazirliq/{id}/fayl/{line}', [PreparationController::class, 'detach'])->name('preparations.detach');
        Route::get('baxis/{id}', [VisitController::class, 'show'])->name('visits.show');
    });

    // Schedule
    Route::middleware('can:see-schedule')->group(function () {
        Route::get('layihe/{id}/qrafik', [ScheduleController::class, 'index'])->name('schedule');
        Route::get('layihe/{id}/qrafik/versiyalar', [ScheduleController::class, 'versions'])->name('schedule.versions');
        Route::get('qrafik/{id}', [ScheduleTaskController::class, 'show'])->name('schedule.show');
    });
    Route::middleware('can:edit-schedule')->group(function () {
        Route::get('layihe/{id}/qrafik/yeni', [ScheduleTaskController::class, 'create'])->name('schedule.create');
        Route::post('layihe/{id}/qrafik/yeni', [ScheduleTaskController::class, 'store']);
        Route::post('layihe/{id}/qrafik/tarixler', [ScheduleController::class, 'prepare'])->name('schedule.prepare');
        Route::get('layihe/{id}/qrafik/tesdiq', [ScheduleController::class, 'review'])->name('schedule.review');
        Route::post('layihe/{id}/qrafik/tesdiq', [ScheduleController::class, 'approve']);
        Route::delete('layihe/{id}/qrafik/tesdiq', [ScheduleController::class, 'discard']);
        Route::get('layihe/{id}/qrafik/yukle', [ScheduleTableController::class, 'create'])->name('schedule.load');
        Route::post('layihe/{id}/qrafik/yukle', [ScheduleTableController::class, 'store']);
        Route::get('layihe/{id}/qrafik/excel', [ScheduleTableController::class, 'excel'])->name('schedule.excel');
        Route::get('qrafik/{id}/duzelis', [ScheduleTaskController::class, 'edit'])->name('schedule.edit');
        Route::put('qrafik/{id}/duzelis', [ScheduleTaskController::class, 'update']);
        Route::get('qrafik/{id}/evvelki', [ScheduleTaskController::class, 'previous'])->name('schedule.previous');
        Route::post('qrafik/{id}/evvelki', [ScheduleTaskController::class, 'link']);
        Route::delete('qrafik/{id}/evvelki/{line}', [ScheduleTaskController::class, 'unlink'])->name('schedule.unlink');
        Route::get('qrafik/{id}/material', [ScheduleTaskController::class, 'material'])->name('schedule.material');
        Route::post('qrafik/{id}/material', [ScheduleTaskController::class, 'saveMaterial']);
        Route::delete('qrafik/{id}/material/{line}', [ScheduleTaskController::class, 'dropMaterial'])->name('schedule.material.drop');
        Route::post('qrafik/{id}/bitib', [ScheduleTaskController::class, 'finish'])->name('schedule.finish');
        Route::post('qrafik/{id}/cixar', [ScheduleTaskController::class, 'leave'])->name('schedule.leave');
        Route::post('qrafik/{id}/qalsin', [ScheduleTaskController::class, 'stay'])->name('schedule.stay');
    });

    // Changing preparations and visits
    Route::middleware('can:edit-preparations')->group(function () {
        Route::get('layihe/{id}/hazirliq/yeni', [PreparationController::class, 'create'])->name('preparations.create');
        Route::post('layihe/{id}/hazirliq/yeni', [PreparationController::class, 'store']);
        Route::get('layihe/{id}/hazirliq/sablon', [PreparationController::class, 'pick'])->name('preparations.pick');
        Route::post('layihe/{id}/hazirliq/sablon', [PreparationController::class, 'take']);
        Route::post('layihe/{id}/hazirliq/saxla', [PreparationController::class, 'keep'])->name('preparations.keep');
        Route::get('hazirliq/{id}/duzelis', [PreparationController::class, 'edit'])->name('preparations.edit');
        Route::put('hazirliq/{id}/duzelis', [PreparationController::class, 'update']);
        Route::post('hazirliq/{id}/lazim-deyil', [PreparationController::class, 'skip'])->name('preparations.skip');
        Route::post('hazirliq/{id}/ac', [PreparationController::class, 'reopen'])->name('preparations.reopen');
        Route::get('hazirliq/sablonlar', [PreparationTemplateController::class, 'index'])->name('preparations.templates');
        Route::get('hazirliq/sablonlar/yeni', [PreparationTemplateController::class, 'create'])->name('preparations.templates.create');
        Route::post('hazirliq/sablonlar/yeni', [PreparationTemplateController::class, 'store']);
        Route::get('hazirliq/sablonlar/{id}', [PreparationTemplateController::class, 'edit'])->name('preparations.templates.edit');
        Route::put('hazirliq/sablonlar/{id}', [PreparationTemplateController::class, 'update']);
        Route::delete('hazirliq/sablonlar/{id}', [PreparationTemplateController::class, 'destroy']);
        Route::get('layihe/{id}/baxis/yeni', [VisitController::class, 'create'])->name('visits.create');
        Route::post('layihe/{id}/baxis/yeni', [VisitController::class, 'store']);
        Route::delete('baxis/{id}', [VisitController::class, 'destroy'])->name('visits.drop');
        Route::get('baxis/{id}/duzelis', [VisitController::class, 'edit'])->name('visits.edit');
        Route::put('baxis/{id}/duzelis', [VisitController::class, 'update']);
        Route::post('baxis/{id}/foto', [VisitController::class, 'photos'])->name('visits.photos');
        Route::delete('baxis/{id}/foto/{line}', [VisitController::class, 'removePhoto'])->name('visits.photo');
    });

    // Estimates
    Route::middleware('can:import-estimates')->group(function () {
        Route::get('layihe/{id}/smeta', [EstimateController::class, 'create'])->name('estimates.create');
        Route::post('layihe/{id}/smeta', [EstimateController::class, 'upload'])->name('estimates.upload');
        Route::get('layihe/{id}/smeta/yeni', [EstimateController::class, 'blank'])->name('estimates.blank');
        Route::post('layihe/{id}/smeta/yeni', [EstimateController::class, 'storeBlank']);
        Route::delete('smeta/{id}', [EstimateController::class, 'destroy'])->name('estimates.drop');
        Route::get('smeta/{id}/duzelis', [EstimateController::class, 'edit'])->name('estimates.edit');
        Route::put('smeta/{id}/duzelis', [EstimateController::class, 'update']);
        Route::get('smeta/{id}/setir', [EstimateLineController::class, 'create'])->name('estimates.line');
        Route::post('smeta/{id}/setir', [EstimateLineController::class, 'store']);
        Route::get('smeta/{id}/setir/{line}', [EstimateLineController::class, 'edit'])->name('estimates.line.edit');
        Route::put('smeta/{id}/setir/{line}', [EstimateLineController::class, 'update']);
        Route::delete('smeta/{id}/setir/{line}', [EstimateLineController::class, 'destroy']);
        Route::get('smeta/{id}/yeni-versiya', [EstimateUpdateController::class, 'create'])->name('estimates.renew');
        Route::post('smeta/{id}/yeni-versiya', [EstimateUpdateController::class, 'upload']);
        Route::get('smeta/{id}/yeni-versiya/muqayise', [EstimateUpdateController::class, 'compare'])->name('estimates.compare');
        Route::post('smeta/{id}/yeni-versiya/muqayise', [EstimateUpdateController::class, 'store']);
        Route::get('smeta/{id}/excel', [EstimateUpdateController::class, 'excel'])->name('estimates.excel');
        Route::get('smeta/{id}/qiymetler', [EstimateLineController::class, 'prices'])->name('estimates.prices');
        Route::post('smeta/{id}/qiymetler', [EstimateLineController::class, 'savePrices']);
        Route::get('smeta/yoxlama/{id}', [EstimateController::class, 'preview'])->name('estimates.preview');
        Route::post('smeta/yoxlama/{id}', [EstimateController::class, 'store'])->name('estimates.store');
        Route::get('smeta/sablon', [EstimateController::class, 'template'])->name('estimates.template');
    });

    Route::middleware('can:see-estimates')->group(function () {
        Route::get('smeta/{id}', [EstimateController::class, 'show'])->name('estimates.show');
        Route::get('smeta/{id}/versiya/{number}', [EstimateController::class, 'past'])->name('estimates.version');
    });
    Route::get('smeta/{id}/fayl/{number?}', [EstimateController::class, 'file'])->middleware(['can:see-estimates', 'can:see-costs'])->name('estimates.file');

    // Suppliers and purchase orders
    Route::middleware('can:see-purchases')->group(function () {
        Route::get('techizatcilar', [SupplierController::class, 'index'])->name('suppliers');
        Route::get('techizatci/{id}', [SupplierController::class, 'show'])->name('suppliers.show');
        Route::get('satinalma', [PurchaseController::class, 'index'])->name('purchases');
        Route::get('satinalma/{id}', [PurchaseController::class, 'show'])->name('orders.show');
    });
    Route::middleware('can:edit-purchases')->group(function () {
        Route::get('techizatcilar/yeni', [SupplierController::class, 'create'])->name('suppliers.create');
        Route::post('techizatcilar', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::get('techizatci/{id}/duzelis', [SupplierController::class, 'edit'])->name('suppliers.edit');
        Route::put('techizatci/{id}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::post('satinalma/setir/{line}', [PurchaseController::class, 'decide'])->name('purchases.decide');
        Route::get('layihe/{id}/satinalma/yeni', [PurchaseController::class, 'create'])->name('orders.create');
        Route::post('layihe/{id}/satinalma', [PurchaseController::class, 'store'])->name('orders.store');
        Route::put('satinalma/{id}', [PurchaseController::class, 'update'])->name('orders.update');
        Route::post('satinalma/{id}/tarix', [PurchaseController::class, 'expect'])->name('orders.expect');
        Route::post('satinalma/{id}/legv', [PurchaseController::class, 'cancel'])->name('orders.cancel');
    });

    // Material requests
    Route::middleware('can:see-requests')->group(function () {
        Route::get('layihe/{id}/sifarisler', [RequestController::class, 'index'])->name('requests');
        Route::get('sifaris/{id}', [RequestController::class, 'show'])->name('requests.show');
    });
    Route::middleware('can:edit-requests')->group(function () {
        Route::get('layihe/{id}/sifaris/yeni', [RequestController::class, 'create'])->name('requests.create');
        Route::post('layihe/{id}/sifaris/yeni', [RequestController::class, 'store']);
        Route::get('sifaris/{id}/material', [RequestController::class, 'pickLine'])->name('requests.line');
        Route::post('sifaris/{id}/material', [RequestController::class, 'addLine']);
        Route::delete('sifaris/{id}/material/{line}', [RequestController::class, 'removeLine'])->name('requests.remove');
        Route::delete('layihe/{id}/sifaris/{request}', [RequestController::class, 'destroy'])->name('requests.drop');
        Route::post('sifaris/{id}/gonder', [RequestController::class, 'send'])->name('requests.send');
        Route::post('sifaris/{id}/legv/{line?}', [RequestController::class, 'cancel'])->name('requests.cancel');
    });

    // What the customer has to agree to before it is bought
    Route::middleware('can:see-approvals')->group(function () {
        Route::get('layihe/{id}/tesdiqler', [ApprovalController::class, 'index'])->name('approvals');
        Route::get('layihe/{id}/tesdiqler/excel', [ApprovalController::class, 'excel'])->name('approvals.excel');
        Route::get('tesdiq/{id}', [ApprovalController::class, 'show'])->name('approvals.show');
        Route::get('tesdiq/{id}/cap', [ApprovalController::class, 'print'])->name('approvals.print');
    });
    Route::middleware('can:edit-approvals')->group(function () {
        Route::get('layihe/{id}/tesdiq/yeni', [ApprovalController::class, 'create'])->name('approvals.create');
        Route::post('layihe/{id}/tesdiq/yeni', [ApprovalController::class, 'store']);
        Route::delete('layihe/{id}/tesdiq/{line}', [ApprovalController::class, 'destroy'])->name('approvals.drop');
        Route::get('tesdiq/{id}/duzelis', [ApprovalController::class, 'edit'])->name('approvals.edit');
        Route::put('tesdiq/{id}/duzelis', [ApprovalController::class, 'update']);
        Route::post('tesdiq/{id}/yoxlama', [ApprovalController::class, 'handIn'])->name('approvals.check');
        Route::post('tesdiq/{id}/yeni-versiya', [ApprovalController::class, 'renew'])->name('approvals.renew');
        Route::get('tesdiq/{id}/variant', [ApprovalOptionController::class, 'create'])->name('approvals.option');
        Route::post('tesdiq/{id}/variant', [ApprovalOptionController::class, 'store']);
        Route::get('tesdiq/{id}/variant/{line}', [ApprovalOptionController::class, 'edit'])->name('approvals.option.edit');
        Route::put('tesdiq/{id}/variant/{line}', [ApprovalOptionController::class, 'update']);
        Route::delete('tesdiq/{id}/variant/{line}', [ApprovalOptionController::class, 'destroy']);
        Route::post('tesdiq/{id}/variant/{line}/fayl', [ApprovalOptionController::class, 'attach'])->name('approvals.attach');
        Route::delete('tesdiq/{id}/fayl/{line}', [ApprovalOptionController::class, 'detach'])->name('approvals.detach');
    });
    Route::middleware('can:send-approvals')->group(function () {
        Route::post('tesdiq/{id}/geri', [ApprovalController::class, 'giveBack'])->name('approvals.back');
        Route::post('tesdiq/{id}/gonder', [ApprovalController::class, 'send'])->name('approvals.send');
        Route::post('tesdiq/{id}/kagiz', [ApprovalController::class, 'paper'])->name('approvals.paper');
        Route::post('tesdiq/{id}/legv', [ApprovalController::class, 'cancel'])->name('approvals.cancel');
        Route::get('layihe/{id}/tesdiqler/qaydalar', [ApprovalRuleController::class, 'index'])->name('approvals.rules');
        Route::post('layihe/{id}/tesdiqler/qaydalar', [ApprovalRuleController::class, 'update']);
        Route::get('layihe/{id}/tesdiqler/qaydalar/movqe', [ApprovalRuleController::class, 'pick'])->name('approvals.rule');
        Route::post('layihe/{id}/tesdiqler/qaydalar/movqe', [ApprovalRuleController::class, 'store']);
        Route::delete('layihe/{id}/tesdiqler/qaydalar/movqe/{line}', [ApprovalRuleController::class, 'destroy'])->name('approvals.rule.drop');
    });

    // Stock and deliveries
    Route::middleware('can:see-stock')->group(function () {
        Route::get('layihe/{id}/anbar', [StockController::class, 'index'])->name('stock');
        Route::get('layihe/{id}/smetadan-kenar', [OutsideController::class, 'index'])->name('extras');
        Route::get('layihe/{id}/smetadan-kenar/excel', [OutsideController::class, 'excel'])->name('extras.excel');
        Route::get('layihe/{id}/anbar/{item}', [StockController::class, 'show'])->name('stock.item');
        Route::get('qebul/{id}', [ReceiptController::class, 'show'])->name('receipts.show');
        Route::get('layihe/{id}/kocurmeler', [TransferController::class, 'index'])->name('transfers');
        Route::get('kocurme/{id}', [TransferController::class, 'show'])->name('transfers.show');
    });
    Route::middleware('can:reserve-stock')->group(function () {
        Route::get('layihe/{id}/anbar/{item}/rezerv', [ReserveController::class, 'form'])->name('stock.reserve');
        Route::post('layihe/{id}/anbar/{item}/rezerv', [ReserveController::class, 'store']);
        Route::post('anbar/rezerv/{line}/burax', [ReserveController::class, 'release'])->name('stock.release');
        Route::get('layihe/{id}/anbar/{item}/kocurme', [TransferController::class, 'create'])->name('transfers.create');
        Route::post('layihe/{id}/anbar/{item}/kocurme', [TransferController::class, 'store']);
        Route::post('kocurme/{id}/geri', [TransferController::class, 'withdraw'])->name('transfers.withdraw');
    });
    Route::middleware('can:decide-transfers')->group(function () {
        Route::post('kocurme/{id}/tesdiq', [TransferController::class, 'confirm'])->name('transfers.confirm');
        Route::post('kocurme/{id}/imtina', [TransferController::class, 'refuse'])->name('transfers.refuse');
        Route::post('kocurme/{id}/legv', [TransferController::class, 'cancel'])->name('transfers.cancel');
    });
    Route::middleware('can:keep-stock')->group(function () {
        Route::get('layihe/{id}/anbar/{item}/{action}', [StockController::class, 'form'])->name('stock.move');
        Route::post('layihe/{id}/anbar/{item}/{action}', [StockController::class, 'store']);
        Route::post('anbar/hereket/{id}/geri', [StockController::class, 'reverse'])->name('stock.reverse');
        Route::get('layihe/{id}/qebul/yeni', [ReceiptController::class, 'create'])->name('receipts.create');
        Route::post('layihe/{id}/qebul/yeni', [ReceiptController::class, 'store']);
        Route::get('qebul/{id}/material', [ReceiptController::class, 'pickLine'])->name('receipts.line');
        Route::post('qebul/{id}/material', [ReceiptController::class, 'addLine']);
        Route::get('qebul/{id}/istifade/{line}', [ReceiptController::class, 'uses'])->name('receipts.uses');
        Route::post('qebul/{id}/istifade/{line}', [ReceiptController::class, 'saveUses']);
        Route::post('qebul/{id}', [ReceiptController::class, 'save'])->name('receipts.save');
        Route::delete('layihe/{id}/qebul/{receipt}', [ReceiptController::class, 'destroy'])->name('receipts.drop');
        Route::post('qebul/{id}/fayl', [ReceiptController::class, 'attach'])->name('receipts.attach');
        Route::post('qebul/{id}/legv', [ReceiptController::class, 'cancel'])->name('receipts.cancel');
    });

    // Daily reports
    Route::middleware('can:see-reports')->group(function () {
        Route::get('layihe/{id}/hesabatlar', [ReportController::class, 'index'])->name('reports');
        Route::get('hesabat/{id}', [ReportController::class, 'show'])->name('reports.show');
    });
    Route::middleware('can:write-reports')->group(function () {
        Route::get('layihe/{id}/hesabat/yeni', [ReportController::class, 'create'])->name('reports.create');
        Route::post('layihe/{id}/hesabat/yeni', [ReportController::class, 'store']);
        Route::get('hesabat/{id}/duzelis', [ReportController::class, 'edit'])->name('reports.edit');
        Route::put('hesabat/{id}/duzelis', [ReportController::class, 'update']);
        Route::get('hesabat/{id}/is', [ReportController::class, 'pickWork'])->name('reports.work');
        Route::post('hesabat/{id}/is', [ReportController::class, 'saveWork']);
        Route::get('hesabat/{id}/texnika', [ReportController::class, 'machines'])->name('reports.machines');
        Route::post('hesabat/{id}/texnika', [ReportController::class, 'saveMachines']);
        Route::get('hesabat/{id}/material', [ReportController::class, 'pickMaterial'])->name('reports.material');
        Route::post('hesabat/{id}/material', [ReportController::class, 'saveMaterial']);
        Route::post('hesabat/{id}/foto', [ReportController::class, 'photos'])->name('reports.photos');
        Route::delete('hesabat/{id}/{part}/{line}', [ReportController::class, 'remove'])->whereIn('part', ['is', 'material', 'foto'])->name('reports.remove');
        Route::delete('layihe/{id}/hesabat/{report}', [ReportController::class, 'destroy'])->name('reports.drop');
        Route::post('hesabat/{id}/gonder', [ReportController::class, 'send'])->name('reports.send');
        Route::post('hesabat/{id}/yeni', [ReportController::class, 'correct'])->name('reports.correct');
    });
    Route::middleware('can:approve-reports')->group(function () {
        Route::post('hesabat/{id}/tesdiq', [ReportController::class, 'approve'])->name('reports.approve');
        Route::post('hesabat/{id}/geri', [ReportController::class, 'sendBack'])->name('reports.back');
    });

    // Masters, crews, contractors and machines: who they are, and on what terms they work in a project
    Route::middleware('can:see-workers')->group(function () {
        Route::get('ustalar', [PerformerController::class, 'index'])->name('performers');
        Route::get('usta/{id}', [PerformerController::class, 'show'])->name('performers.show');
        Route::get('texnikalar', [MachineController::class, 'index'])->name('machines');
        Route::get('texnika/{id}', [MachineController::class, 'show'])->name('machines.show');
        Route::get('layihe/{id}/ustalar', [DealController::class, 'index'])->name('deals');
        Route::get('razilasma/{id}', [DealController::class, 'show'])->name('deals.show');
    });
    Route::middleware('can:mark-workers')->group(function () {
        Route::get('usta/{id}/duzelis', [PerformerController::class, 'edit'])->name('performers.edit');
        Route::put('usta/{id}/duzelis', [PerformerController::class, 'update']);
        Route::delete('usta/{id}', [PerformerController::class, 'destroy'])->name('performers.drop');
        Route::get('texnika/{id}/duzelis', [MachineController::class, 'edit'])->name('machines.edit');
        Route::put('texnika/{id}/duzelis', [MachineController::class, 'update']);
        Route::delete('texnika/{id}', [MachineController::class, 'destroy'])->name('machines.drop');
        Route::get('layihe/{id}/texnika/yeni', [DealController::class, 'machine'])->name('deals.machine');
        Route::post('layihe/{id}/texnika/yeni', [DealController::class, 'arrive']);
        Route::post('razilasma/{id}/getdi', [DealController::class, 'leave'])->name('deals.leave');
    });
    Route::middleware('can:edit-terms')->group(function () {
        Route::get('layihe/{id}/razilasma/yeni', [DealController::class, 'create'])->name('deals.create');
        Route::post('layihe/{id}/razilasma/yeni', [DealController::class, 'store']);
        Route::get('layihe/{id}/razilasma/setir', [DealController::class, 'line'])->name('deals.line');
        Route::delete('layihe/{id}/razilasma/{line}', [DealController::class, 'destroy'])->name('deals.drop');
        Route::get('razilasma/{id}/duzelis', [DealController::class, 'edit'])->name('deals.edit');
        Route::put('razilasma/{id}/duzelis', [DealController::class, 'update']);
    });
    Route::post('razilasma/{id}/qiymet', [DealController::class, 'price'])->middleware('can:edit-wages')->name('deals.price');

    // Who came, days off, salaries
    Route::get('layihe/{id}/davamiyyet', [AttendanceController::class, 'show'])->middleware('can:see-workers')->name('attendance');
    Route::post('layihe/{id}/davamiyyet', [AttendanceController::class, 'save'])->middleware('can:mark-workers');
    Route::get('layihe/{id}/maas', [SalaryController::class, 'show'])->middleware('can:see-workers')->name('salaries');
    Route::post('layihe/{id}/maas', [SalaryController::class, 'confirm'])->middleware('can:approve-reports');
    Route::middleware('can:edit-tasks')->group(function () {
        Route::get('istirahet', [DayOffController::class, 'index'])->name('days-off');
        Route::post('istirahet', [DayOffController::class, 'store']);
        Route::delete('istirahet/{id}', [DayOffController::class, 'destroy'])->name('days-off.drop');
    });

    // What is accrued: by hand, by a stage, who decides, how it is divided
    Route::middleware('can:see-workers')->group(function () {
        Route::get('hesablama/{id}', [AccrualController::class, 'show'])->name('accruals.show');
        // Only its author.
        Route::post('hesablama/{id}/geri', [AccrualController::class, 'withdraw'])->name('accruals.withdraw');
    });
    Route::post('razilasma/{id}/merhele/{line}', [AccrualController::class, 'finish'])->middleware('can:mark-workers')->name('deals.stage');
    Route::middleware('can:edit-terms')->group(function () {
        Route::get('razilasma/{id}/hesabla', [AccrualController::class, 'create'])->name('accruals.create');
        Route::post('razilasma/{id}/hesabla', [AccrualController::class, 'store']);
        Route::get('razilasma/{id}/bizimkiler', [AccrualController::class, 'ours'])->name('deals.settle');
        Route::post('razilasma/{id}/bizimkiler', [AccrualController::class, 'settle']);
    });
    Route::middleware('can:approve-reports')->group(function () {
        Route::post('hesablama/{id}/tesdiq', [AccrualController::class, 'confirm'])->name('accruals.confirm');
        Route::post('hesablama/{id}/imtina', [AccrualController::class, 'refuse'])->name('accruals.refuse');
        Route::post('hesablama/{id}/legv', [AccrualController::class, 'cancel'])->name('accruals.cancel');
    });
    Route::middleware('can:edit-wages')->group(function () {
        Route::get('hesablama/{id}/bol', [AccrualController::class, 'parts'])->name('accruals.divide');
        Route::post('hesablama/{id}/bol', [AccrualController::class, 'divide']);
    });

    // Installation in the invoice of a supplier: as a line of its own, inside the price of his goods, and whether a master is paid for the same work
    Route::middleware('can:edit-money')->group(function () {
        Route::get('invoys/{id}/montaj/{project?}', [MontageController::class, 'pick'])->name('invoices.montage');
        Route::post('invoys/{id}/montaj/{project}', [MontageController::class, 'add']);
        Route::get('invoys/{id}/bol/{line}', [MontageController::class, 'edit'])->name('invoices.split');
        Route::post('invoys/{id}/bol/{line}', [MontageController::class, 'update']);
        Route::post('invoys/{id}/bol/{line}/yox', [MontageController::class, 'none'])->name('invoices.unsplit');
    });
    Route::post('razilasma/{id}/eyni/{line}', [MontageController::class, 'answer'])->middleware('can:approve-reports')->name('deals.montage');

    // Invoices, payments, expenses, cash
    Route::middleware('can:see-money')->group(function () {
        Route::get('invoyslar', [InvoiceController::class, 'index'])->name('invoices');
        Route::get('invoys/{id}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('odenisler', [PaymentController::class, 'index'])->name('payments');
        Route::get('odenis/{id}', [PaymentController::class, 'show'])->name('payments.show');
        Route::get('xercler', [ExpenseController::class, 'index'])->name('expenses');
        Route::get('xerc/{id}', [ExpenseController::class, 'show'])->name('expenses.show');
    });
    Route::middleware('can:see-cash')->group(function () {
        Route::get('kassa', [CashController::class, 'index'])->name('cash');
        Route::get('kassa/hesabat', [CashController::class, 'report'])->name('cash.report');
        Route::get('kassa/hesabat/excel', [CashController::class, 'excel'])->name('cash.excel');
    });
    Route::middleware('can:edit-money')->group(function () {
        Route::get('invoys/yeni', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('invoys/yeni', [InvoiceController::class, 'store']);
        Route::post('invoys/{id}', [InvoiceController::class, 'save'])->name('invoices.save');
        Route::delete('invoys/{id}', [InvoiceController::class, 'destroy'])->name('invoices.drop');
        Route::get('invoys/{id}/duzelis', [InvoiceController::class, 'edit'])->name('invoices.edit');
        Route::put('invoys/{id}/duzelis', [InvoiceController::class, 'update']);
        Route::get('invoys/{id}/material/{project?}', [InvoiceController::class, 'pickLine'])->name('invoices.line');
        Route::post('invoys/{id}/material/{project}', [InvoiceController::class, 'addLine']);
        Route::post('invoys/{id}/fayl', [InvoiceController::class, 'attach'])->name('invoices.attach');
        Route::post('invoys/{id}/legv', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::get('odenis/yeni', [PaymentController::class, 'create'])->name('payments.create');
        Route::post('odenis/yeni', [PaymentController::class, 'store']);
        Route::get('xerc/yeni', [ExpenseController::class, 'create'])->name('expenses.create');
        Route::post('xerc/yeni', [ExpenseController::class, 'store']);
        Route::get('layihe/{id}/xerc/setir', [ExpenseController::class, 'pickLine'])->name('expenses.line');
        Route::get('xerc/{id}/odenis', [ExpenseController::class, 'payForm'])->name('expenses.pay');
        Route::post('xerc/{id}/odenis', [ExpenseController::class, 'pay']);
        Route::post('xerc/{id}/fayl', [ExpenseController::class, 'attach'])->name('expenses.attach');
        Route::post('xerc/{id}/legv', [ExpenseController::class, 'cancel'])->name('expenses.cancel');
        Route::get('kassa/hesab/yeni', [CashController::class, 'createAccount'])->name('cash.account');
        Route::post('kassa/hesab/yeni', [CashController::class, 'storeAccount']);
        Route::put('kassa/hesab/{id}', [CashController::class, 'renameAccount'])->name('cash.rename');
        Route::get('kassa/{form}/yeni', [CashController::class, 'create'])->whereIn('form', array_keys(CashController::FORMS))->name('cash.create');
        Route::post('kassa/{form}/yeni', [CashController::class, 'store'])->whereIn('form', array_keys(CashController::FORMS));
        Route::post('kassa/emeliyyat/{id}/geri', [CashController::class, 'reverse'])->name('cash.reverse');
    });
    // Many masters of one project are paid at once
    Route::middleware('can:edit-money')->group(function () {
        Route::get('layihe/{id}/odenis-siyahisi', [PayListController::class, 'show'])->name('payments.list');
        Route::post('layihe/{id}/odenis-siyahisi', [PayListController::class, 'store']);
    });
    Route::put('xercler/kateqoriya/novu', [ExpenseController::class, 'coverCategories'])->middleware('can:direct')->name('expenses.covers');
    Route::middleware('can:direct')->group(function () {
        Route::post('xercler/kateqoriya', [ExpenseController::class, 'storeCategory'])->name('expenses.category');
        Route::put('xercler/kateqoriya', [ExpenseController::class, 'renameCategory']);
    });
    Route::post('elave-material/{id}/tesdiq', [StockController::class, 'approve'])->middleware('can:approve-extras')->name('extras.approve');
    Route::get('fayl/{id}', [AttachmentController::class, 'show'])->name('files.show');
    Route::get('fayl/{id}/kicik', [AttachmentController::class, 'tile'])->name('files.tile');

    Route::get('jurnal', [ProjectController::class, 'journal'])->middleware('can:direct')->name('journal');
});
