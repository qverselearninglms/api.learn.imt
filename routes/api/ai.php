<?php

use App\Modules\AI\Controllers\Admin\AiMonitoringController;
use App\Modules\AI\Controllers\Admin\AiKnowledgeBaseController;
use App\Modules\AI\Controllers\SupportAssistantController;
use App\Modules\AI\Controllers\StudyAssistantController;
use App\Modules\AI\Controllers\QuizGeneratorController;
use App\Modules\AI\Controllers\LectureController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->group(function () {
    Route::get('/controls', [AiMonitoringController::class, 'controls']);
    Route::put('/controls/global', [AiMonitoringController::class, 'updateGlobal']);
    Route::put('/controls/features/{feature}', [AiMonitoringController::class, 'updateFeature']);
    Route::get('/overview', [AiMonitoringController::class, 'overview']);
    Route::get('/quality', [AiMonitoringController::class, 'quality']);
    Route::get('/jobs', [AiMonitoringController::class, 'jobs']);
    Route::post('/jobs/{job}/retry', [AiMonitoringController::class, 'retryJob'])->whereNumber('job');
    Route::post('/test-connection', [AiMonitoringController::class, 'testConnection'])->middleware('throttle:2,1,ai-test');
    Route::get('/help-articles', [AiKnowledgeBaseController::class, 'index']);
    Route::post('/help-articles', [AiKnowledgeBaseController::class, 'store']);
    Route::put('/help-articles/{article}', [AiKnowledgeBaseController::class, 'update']);
    Route::delete('/help-articles/{article}', [AiKnowledgeBaseController::class, 'destroy']);
    Route::get('/conversations', [AiMonitoringController::class, 'conversations']);
    Route::get('/conversations/{conversation}', [SupportAssistantController::class, 'staffMessages'])->whereNumber('conversation');
});

Route::prefix('support')->middleware('throttle:120,1,ai-read')->group(function () {
    Route::get('/privacy-notice', [SupportAssistantController::class, 'privacyNotice']);
    Route::post('/privacy-notice', [SupportAssistantController::class, 'acceptPrivacyNotice']);
    Route::get('/conversations', [SupportAssistantController::class, 'conversations']);
    Route::get('/conversations/{conversation}/messages', [SupportAssistantController::class, 'messages']);
    Route::post('/chat', [SupportAssistantController::class, 'chat'])->middleware('throttle:10,1,ai-ask');
    Route::post('/messages/{message}/feedback', [SupportAssistantController::class, 'feedback']);
    Route::post('/conversations/{conversation}/ask-human', [SupportAssistantController::class, 'askHuman']);
    Route::delete('/conversations/{conversation}', [SupportAssistantController::class, 'deleteConversation']);
});

Route::prefix('study')->middleware('throttle:120,1,ai-read')->group(function () {
    Route::get('/notes', [StudyAssistantController::class, 'notes']);
    Route::post('/chat', [StudyAssistantController::class, 'chat'])->middleware('throttle:10,1,ai-ask');
    Route::post('/conversations/{conversationId}/notes', [StudyAssistantController::class, 'saveNote'])->whereNumber('conversationId');
    Route::get('/conversations', [StudyAssistantController::class, 'conversations']);
    Route::get('/conversations/{conversationId}/messages', [StudyAssistantController::class, 'messages'])->whereNumber('conversationId');
    Route::get('/courses/{courseOfferingId}/materials', [StudyAssistantController::class, 'materials'])->whereNumber('courseOfferingId');
    Route::post('/courses/{courseOfferingId}/refresh-materials', [StudyAssistantController::class, 'refreshMaterials'])->whereNumber('courseOfferingId');
    Route::get('/courses/{courseOfferingId}/usage', [StudyAssistantController::class, 'courseUsage'])->whereNumber('courseOfferingId');
});

Route::prefix('quiz')->middleware('throttle:120,1,ai-read')->group(function () {
    Route::get('/practice', [QuizGeneratorController::class, 'practiceSets']);
    Route::get('/practice-sets', [QuizGeneratorController::class, 'studentPractice']);
    Route::post('/practice/{set}/attempt', [QuizGeneratorController::class, 'submitPractice'])->whereNumber('set');
    Route::post('/sets', [QuizGeneratorController::class, 'store'])->middleware('throttle:5,1,ai-quiz');
    Route::get('/sets', [QuizGeneratorController::class, 'index']);
    Route::get('/sets/{set}', [QuizGeneratorController::class, 'show'])->whereNumber('set');
    Route::patch('/sets/{set}/questions/{question}', [QuizGeneratorController::class, 'updateQuestion'])->whereNumber('set')->whereNumber('question');
    Route::post('/sets/{set}/questions/{question}/decision', [QuizGeneratorController::class, 'decideQuestion'])->whereNumber('set')->whereNumber('question');
    Route::post('/sets/{set}/export', [QuizGeneratorController::class, 'export'])->whereNumber('set');
    Route::post('/sets/{set}/publish-practice', [QuizGeneratorController::class, 'publishPractice'])->whereNumber('set');
});

Route::prefix('lectures')->middleware('throttle:120,1,ai-read')->group(function () {
    Route::get('/courses/{courseOfferingId}', [LectureController::class, 'index'])->whereNumber('courseOfferingId');
    Route::post('/', [LectureController::class, 'store'])->middleware('throttle:10,1,ai-ask');
    Route::get('/{recordingId}', [LectureController::class, 'show'])->whereNumber('recordingId');
    Route::put('/{recordingId}/review', [LectureController::class, 'updateReview'])->whereNumber('recordingId');
    Route::post('/{recordingId}/publish', [LectureController::class, 'publish'])->whereNumber('recordingId');
});
