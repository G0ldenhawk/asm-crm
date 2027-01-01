<?php

namespace App\Providers;

use App\Http\Controllers\WhatsAppBridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class WhatsAppBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(base_path('owner-whatsapp/config/menu.php'), 'menu.admin');
        $this->mergeConfigFrom(base_path('owner-whatsapp/config/acl.php'), 'acl');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(base_path('owner-whatsapp/resources/lang'), 'owner_whatsapp');
        $this->loadViewsFrom(base_path('owner-whatsapp/resources/views'), 'owner_whatsapp');
        $this->loadMigrationsFrom(base_path('owner-whatsapp/database/migrations'));

        Route::middleware(['web', 'admin_locale', 'user'])
            ->prefix(config('app.admin_path'))
            ->name('admin.')
            ->group(function () {
                Route::post('/dictation-ru', [\App\Http\Controllers\RuDictationController::class, 'dictateRu'])
                    ->middleware('throttle:6,1')->name('dictation.ru');
                Route::get('/whatsapp', [WhatsAppBridgeController::class, 'index'])->name('whatsapp.index');
                Route::post('/whatsapp/connect', [WhatsAppBridgeController::class, 'connect'])->name('whatsapp.connect');
                Route::post('/whatsapp/reconnect', [WhatsAppBridgeController::class, 'reconnect'])->name('whatsapp.reconnect');
                Route::post('/whatsapp/disconnect', [WhatsAppBridgeController::class, 'disconnect'])->name('whatsapp.disconnect');
                Route::post('/whatsapp/delete', [WhatsAppBridgeController::class, 'deleteSession'])->name('whatsapp.delete');
                Route::get('/whatsapp/qr', [WhatsAppBridgeController::class, 'qr'])->name('whatsapp.qr');
                Route::get('/whatsapp/card/{kind}/{id}/inline', [WhatsAppBridgeController::class, 'cardFirstHistory'])->name('whatsapp.card.inline');
                Route::post('/whatsapp/card/{kind}/{id}/inline', [WhatsAppBridgeController::class, 'cardFirstSend'])->name('whatsapp.card.inline.send');
                Route::get('/whatsapp/conversations/{id}/inline', [WhatsAppBridgeController::class, 'inlineHistory'])->name('whatsapp.conversations.inline');
                Route::post('/whatsapp/conversations/{id}/inline', [WhatsAppBridgeController::class, 'inlineSend'])->name('whatsapp.conversations.inline.send');
                Route::get('/whatsapp/conversations/{id}', [WhatsAppBridgeController::class, 'conversation'])->name('whatsapp.conversations.show');
                Route::post('/whatsapp/conversations/{id}/send', [WhatsAppBridgeController::class, 'send'])->name('whatsapp.conversations.send');
            });

        Route::middleware('api')->post('internal/whatsapp/webhook', [WhatsAppBridgeController::class, 'webhook'])
            ->name('internal.whatsapp.webhook');
    }
}
