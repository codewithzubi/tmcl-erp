<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BarnAllocationController;
use App\Http\Controllers\BonelessProcessingRecordController;
use App\Http\Controllers\BotiProcessingRecordController;
use App\Http\Controllers\CarcassWeightPieceController;
use App\Http\Controllers\StorageTransferController;
use App\Http\Controllers\CaptureEvidenceController;
use App\Http\Controllers\CarcassWeightRecordController;
use App\Http\Controllers\CartonController;
use App\Http\Controllers\CustomerAttachmentController;
use App\Http\Controllers\CustomerContactPersonController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerDiscussionNoteController;
use App\Http\Controllers\CustomerPurchaseOrderController;
use App\Http\Controllers\CustomFieldDefinitionController;
use App\Http\Controllers\BreedController;
use App\Http\Controllers\ExtraMaterialController;
use App\Http\Controllers\ContainerController;
use App\Http\Controllers\PackagingMaterialController;
use App\Http\Controllers\SpecieController;
use App\Http\Controllers\GenderController;
use App\Http\Controllers\MeatTransferEntryController;
use App\Http\Controllers\ExportEntryController;
use App\Http\Controllers\CustomFieldValueController;
use App\Http\Controllers\DispatchController;
use App\Http\Controllers\DutyRosterController;
use App\Http\Controllers\EventLogController;
use App\Http\Controllers\GateEntryAttachmentController;
use App\Http\Controllers\GateEntryController;
use App\Http\Controllers\GrnController;
use App\Http\Controllers\LivestockInspectionController;
use App\Http\Controllers\LivestockSupplyRecordController;
use App\Http\Controllers\LotController;
use App\Http\Controllers\MeatAllocationController;
use App\Http\Controllers\MeatDeductionController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OffalCollectorController;
use App\Http\Controllers\OffalRecoveryController;
use App\Http\Controllers\OffalSettlementController;
use App\Http\Controllers\PacketController;
use App\Http\Controllers\ProposalController;
use App\Http\Controllers\PurchaseRequisitionController;
use App\Http\Controllers\RequirementController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\ShipmentController;
use App\Http\Controllers\SlaughterRecordController;
use App\Http\Controllers\SlaughteringReportEntryController;
use App\Http\Controllers\LoadingReportEntryController;
use App\Http\Controllers\DeboningReportEntryController;
use App\Http\Controllers\StorageSessionController;
use App\Http\Controllers\DoctorController;
use App\Http\Controllers\MeatCheckerController;
use App\Http\Controllers\StorageUnitController;
use App\Http\Controllers\SupplierAttachmentController;
use App\Http\Controllers\SupplierContactPersonController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierPurchaseOrderController;
use App\Http\Controllers\SupplierQuotationController;
use App\Http\Controllers\SupplierSettlementController;
use App\Http\Controllers\SystemSettingController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VeterinaryInspectionController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);
// Login screen > Server Settings: checks an administrator's email/password on the
// server being switched to (no token is made). Throttled against guessing.
Route::post('/server-settings/check', [AuthController::class, 'serverSettingsCheck'])->middleware('throttle:10,1');
Route::post('/sync/receive', \App\Http\Controllers\SyncReceiveController::class); // key-checked, outside sanctum
Route::post('/sync/blocks', \App\Http\Controllers\SyncBlocksController::class); // key-checked, outside sanctum (hub only)
Route::post('/sync/pull', \App\Http\Controllers\SyncPullController::class); // key-checked, outside sanctum (hub only)

// CheckRolePermission: saves/edits/deletes follow the Roles permission matrix (after login is known).
Route::middleware(['auth:sanctum', \App\Http\Middleware\CheckRolePermission::class])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/sync/status', \App\Http\Controllers\SyncStatusController::class);
    Route::get('/data-version', \App\Http\Controllers\DataVersionController::class); // screens reload when this changes
    Route::get('/bundle', \App\Http\Controllers\BundleController::class); // 12 Dec 2026: many lists in one request
    Route::post('/change-password', [AuthController::class, 'changePassword']);

    // Administration
    Route::apiResource('roles', RoleController::class);
    Route::get('/users/{user}/devices', [\App\Http\Controllers\UserDeviceController::class, 'index']);
    Route::post('/users/{user}/devices/{device}/approve', [\App\Http\Controllers\UserDeviceController::class, 'approve']);
    Route::post('/users/{user}/devices/{device}/remove', [\App\Http\Controllers\UserDeviceController::class, 'remove']);
    Route::apiResource('users', UserController::class);
    Route::apiResource('event-logs', EventLogController::class)->except('update');
    Route::get('/settings', [SystemSettingController::class, 'show']);
    Route::put('/settings', [SystemSettingController::class, 'update']);
    Route::apiResource('notifications', NotificationController::class)->only(['index', 'store', 'destroy']);
    Route::post('/notifications/{notification}/mark-read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
    Route::apiResource('custom-field-definitions', CustomFieldDefinitionController::class);
    Route::apiResource('breeds', BreedController::class);
    Route::apiResource('extra-materials', ExtraMaterialController::class);
    Route::apiResource('packaging-materials', PackagingMaterialController::class);
    Route::apiResource('species', SpecieController::class);
    Route::apiResource('genders', GenderController::class);
    Route::apiResource('offal-collectors', OffalCollectorController::class);
    Route::apiResource('meat-transfer-entries', MeatTransferEntryController::class)->only(['index', 'store', 'destroy']);
    Route::post('containers/generate', [ContainerController::class, 'generate']);
    Route::apiResource('containers', ContainerController::class)->only(['index', 'update', 'destroy']);
    Route::apiResource('export-entries', ExportEntryController::class)->only(['index', 'store', 'destroy']);
    Route::get('/custom-field-values', [CustomFieldValueController::class, 'index']);
    Route::put('/custom-field-values', [CustomFieldValueController::class, 'upsert']);
    Route::apiResource('shifts', ShiftController::class);
    Route::apiResource('duty-rosters', DutyRosterController::class);

    // CRM
    Route::apiResource('customers', CustomerController::class);
    Route::apiResource('customer-contact-persons', CustomerContactPersonController::class)->except('show');
    Route::apiResource('customer-discussion-notes', CustomerDiscussionNoteController::class)->only(['index', 'store', 'destroy']);
    Route::apiResource('customer-attachments', CustomerAttachmentController::class)->only(['index', 'store', 'destroy']);
    Route::apiResource('requirements', RequirementController::class);
    Route::apiResource('proposals', ProposalController::class);
    Route::apiResource('customer-purchase-orders', CustomerPurchaseOrderController::class);
    Route::apiResource('sales-orders', SalesOrderController::class);

    // Supplier
    Route::apiResource('suppliers', SupplierController::class);
    Route::apiResource('supplier-contact-persons', SupplierContactPersonController::class)->except('show');
    Route::apiResource('supplier-attachments', SupplierAttachmentController::class)->only(['index', 'store', 'destroy']);
    Route::apiResource('livestock-supply-records', LivestockSupplyRecordController::class)->only(['index', 'store', 'destroy']);

    // Procurement
    Route::apiResource('purchase-requisitions', PurchaseRequisitionController::class);
    Route::apiResource('supplier-quotations', SupplierQuotationController::class);
    Route::apiResource('supplier-purchase-orders', SupplierPurchaseOrderController::class);

    // Gate Management
    Route::apiResource('gate-entries', GateEntryController::class);
    Route::apiResource('gate-entry-attachments', GateEntryAttachmentController::class)->only(['index', 'store', 'destroy']);

    // Pipeline: GRN -> Livestock Inspection -> Barn Allocation -> Lot
    Route::apiResource('grns', GrnController::class);
    Route::apiResource('livestock-inspections', LivestockInspectionController::class);
    Route::apiResource('barn-allocations', BarnAllocationController::class);
    Route::apiResource('lots', LotController::class);
    Route::post('/lots/{lot}/hold', [LotController::class, 'hold']);
    Route::post('/lots/{lot}/release', [LotController::class, 'release']);

    // Slaughter -> Carcass Weight -> Veterinary Inspection -> Meat Deduction
    Route::apiResource('slaughter-records', SlaughterRecordController::class);
    Route::put('/slaughter-records/{slaughterRecord}/supplier-target', [SlaughterRecordController::class, 'supplierTarget']);
    Route::post('/slaughter-records/{slaughterRecord}/add-option', [SlaughterRecordController::class, 'addOption']);
    Route::post('/slaughter-records/{slaughterRecord}/reopen', [SlaughterRecordController::class, 'reopen']);
    Route::get('/slaughter-records/{slaughterRecord}/close-check', [SlaughterRecordController::class, 'closeCheck']);
    Route::post('/slaughter-records/{slaughterRecord}/transfer-tags', [SlaughterRecordController::class, 'transferTags']);
    Route::post('/slaughter-records/{slaughterRecord}/merge', [SlaughterRecordController::class, 'merge']);
    Route::apiResource('offal-recoveries', OffalRecoveryController::class);
    // Dec 2026 — before apiResource, so "deleted" / "bulk-delete" are not read as a record id.
    Route::get('/carcass-weight-records/data-check', [CarcassWeightRecordController::class, 'dataCheck']);
    Route::get('/carcass-weight-records/manifest', [CarcassWeightRecordController::class, 'manifest']); // 15 Dec 2026: ids + fingerprints
    Route::get('/carcass-weight-records/deleted', [CarcassWeightRecordController::class, 'deleted']);
    Route::post('/carcass-weight-records/bulk-delete', [CarcassWeightRecordController::class, 'bulkDestroy']);
    Route::post('/carcass-weight-records/hook-fix', [CarcassWeightRecordController::class, 'hookFix']);
    Route::post('/carcass-weight-records/signed-add', [CarcassWeightRecordController::class, 'storeSigned']);
    Route::post('/carcass-weight-records/approve-many', [CarcassWeightRecordController::class, 'approveMany']);
    Route::post('/carcass-weight-records/{id}/restore', [CarcassWeightRecordController::class, 'restore'])->whereNumber('id');
    Route::apiResource('carcass-weight-records', CarcassWeightRecordController::class);
    Route::post('/carcass-weight-records/{carcass_weight_record}/lock', [CarcassWeightRecordController::class, 'lock']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/unlock', [CarcassWeightRecordController::class, 'unlock']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/approve', [CarcassWeightRecordController::class, 'approve']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/unlock-piece', [CarcassWeightRecordController::class, 'unlockPiece']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/edit-piece', [CarcassWeightRecordController::class, 'editPiece']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/reject-piece', [CarcassWeightRecordController::class, 'rejectPiece']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/minus-piece', [CarcassWeightRecordController::class, 'minusPiece']);
    Route::post('/carcass-weight-records/{carcass_weight_record}/undo-reject', [CarcassWeightRecordController::class, 'undoReject']);
    Route::apiResource('capture-evidence', CaptureEvidenceController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('/capture-evidence/{uuid}/file', [CaptureEvidenceController::class, 'file']);
    Route::get('/carcass-weight-pieces', [CarcassWeightPieceController::class, 'index']);
    Route::post('/carcass-weight-pieces', [CarcassWeightPieceController::class, 'store']);
    Route::put('/carcass-weight-pieces/{carcass_weight_piece}', [CarcassWeightPieceController::class, 'update']);
    Route::delete('/carcass-weight-pieces/{carcass_weight_piece}', [CarcassWeightPieceController::class, 'destroy']);
    Route::apiResource('storage-transfers', StorageTransferController::class)->only(['index', 'store']);
    Route::apiResource('veterinary-inspections', VeterinaryInspectionController::class);
    Route::apiResource('meat-deductions', MeatDeductionController::class)->except('show');
    Route::apiResource('slaughtering-report-entries', SlaughteringReportEntryController::class)->except('show');
    Route::apiResource('loading-report-entries', LoadingReportEntryController::class)->except('show');
    Route::apiResource('deboning-report-entries', DeboningReportEntryController::class)->except('show');

    // Settlement & Allocation
    Route::apiResource('supplier-settlements', SupplierSettlementController::class);
    Route::apiResource('offal-settlements', OffalSettlementController::class)->except('show');
    Route::apiResource('meat-allocations', MeatAllocationController::class);

    // Cold Storage
    // Before the resource route so 'adjust-batch' isn't read as a {storage_unit} id.
    Route::post('/storage-units/adjust-batch', [StorageUnitController::class, 'adjustBatch']);
    Route::post('/storage-units/{storageUnit}/adjust', [StorageUnitController::class, 'adjust']);
    Route::apiResource('storage-units', StorageUnitController::class);
    Route::apiResource('doctors', DoctorController::class);
    Route::apiResource('meat-checkers', MeatCheckerController::class);
    Route::apiResource('storage-sessions', StorageSessionController::class);

    // Processing
    Route::apiResource('boneless-processing-records', BonelessProcessingRecordController::class);
    // 15 Dec 2026 — Boneless IDs (B-01 …) and their cartons.
    Route::apiResource('boneless-batches', \App\Http\Controllers\BonelessBatchController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('boneless-batches/{bonelessBatch}/cartons', [\App\Http\Controllers\BonelessBatchController::class, 'addCarton']);
    Route::put('boneless-cartons/{bonelessCarton}', [\App\Http\Controllers\BonelessBatchController::class, 'updateCarton']);
    Route::post('boneless-cartons/{bonelessCarton}/lock', [\App\Http\Controllers\BonelessBatchController::class, 'lockCarton']);
    Route::post('boneless-cartons/{bonelessCarton}/unlock', [\App\Http\Controllers\BonelessBatchController::class, 'unlockCarton']);
    Route::delete('boneless-cartons/{bonelessCarton}', [\App\Http\Controllers\BonelessBatchController::class, 'destroyCarton']);
    Route::get('carton-stock', [\App\Http\Controllers\CartonMovementController::class, 'stock']);
    Route::get('carton-movements', [\App\Http\Controllers\CartonMovementController::class, 'movements']);
    Route::post('carton-moves', [\App\Http\Controllers\CartonMovementController::class, 'move']);
    Route::get('carton-shipments', [\App\Http\Controllers\CartonMovementController::class, 'shipments']);
    Route::post('carton-shipments', [\App\Http\Controllers\CartonMovementController::class, 'ship']);
    Route::put('carton-shipments/{cartonShipment}', [\App\Http\Controllers\CartonMovementController::class, 'updateShipment']);
    Route::post('carton-shipments/{cartonShipment}/cartons', [\App\Http\Controllers\CartonMovementController::class, 'addToShipment']);
    Route::delete('carton-shipments/{cartonShipment}/cartons/{bonelessCarton}', [\App\Http\Controllers\CartonMovementController::class, 'removeFromShipment']);
    Route::post('carton-shipments/{cartonShipment}/dispatch', [\App\Http\Controllers\CartonMovementController::class, 'dispatchShipment']);
    Route::delete('carton-shipments/{cartonShipment}', [\App\Http\Controllers\CartonMovementController::class, 'cancelShipment']);
    Route::apiResource('tag-templates', \App\Http\Controllers\TagTemplateController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::apiResource('boti-processing-records', BotiProcessingRecordController::class);

    // Packaging
    Route::apiResource('packets', PacketController::class);
    Route::apiResource('cartons', CartonController::class);

    // Logistics
    Route::apiResource('shipments', ShipmentController::class);
    Route::apiResource('dispatches', DispatchController::class);
});
