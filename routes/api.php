<?php

declare(strict_types=1);

use App\Controllers\Account;
use App\Controllers\Admin;
use App\Controllers\BannerController;
use App\Controllers\CartController;
use App\Controllers\CheckoutController;
use App\Controllers\HealthController;
use App\Controllers\NewsletterController;
use App\Controllers\OrderController;
use App\Controllers\ShopController;
use App\Controllers\SiteController;
use App\Controllers\StockAlertController;
use App\Core\Router;
use App\Middleware\IdentifyBuyer;
use App\Middleware\RequireClientKey;
use App\Middleware\RequireCustomer;
use App\Middleware\RequireStaff;

/*
 * Every API route lives in this file.
 * Everything except /v1/health is only reachable by the retail website (X-Client-Key).
 * Account routes also need a customer login token, admin routes a staff login token (Authorization: Bearer …).
 * Cart routes work for guests too: their cart is found by the token of their cart cookie (X-Cart-Token).
 */
return static function (Router $router): void {
    $router->get('/v1/health', [HealthController::class, 'show']);

    $router->group('/v1', static function (Router $router): void {
        $router->get('/site', [SiteController::class, 'show']);

        // The shop
        $router->get('/shop/sections', [ShopController::class, 'sections']);
        $router->get('/products', [ShopController::class, 'products']);
        $router->get('/products/{slug:[a-z0-9-]+}', [ShopController::class, 'product']);
        $router->get('/banners', [BannerController::class, 'index']);
        $router->post('/stock-alerts', [StockAlertController::class, 'store'], [IdentifyBuyer::class]);

        // The newsletter: signing up (with a confirmation email), confirming, unsubscribing
        $router->post('/newsletter', [NewsletterController::class, 'subscribe']);
        $router->post('/newsletter/confirm', [NewsletterController::class, 'confirm']);
        $router->post('/newsletter/unsubscribe', [NewsletterController::class, 'unsubscribe']);

        // The cart, for guests and customers
        $router->group('/cart', static function (Router $router): void {
            $router->get('', [CartController::class, 'show']);
            $router->post('/items', [CartController::class, 'add']);
            $router->put('/items/{id:\d+}', [CartController::class, 'update']);
            $router->delete('/items/{id:\d+}', [CartController::class, 'remove']);
            $router->put('/discount', [CartController::class, 'applyCode']);
            $router->delete('/discount', [CartController::class, 'removeCode']);
        }, [IdentifyBuyer::class]);

        // Checkout and orders, for guests and customers
        $router->post('/checkout', [CheckoutController::class, 'place'], [IdentifyBuyer::class]);
        $router->get('/orders/{orderNo:[A-Z0-9-]+}', [OrderController::class, 'show']);
        $router->post('/orders/{orderNo:[A-Z0-9-]+}/cancel', [OrderController::class, 'cancel']);
        $router->post('/orders/{orderNo:[A-Z0-9-]+}/returns', [OrderController::class, 'requestReturn']);
        $router->post('/orders/{orderNo:[A-Z0-9-]+}/reviews', [OrderController::class, 'review']);

        // Customer accounts
        $router->post('/account/signup', [Account\AuthController::class, 'signup']);
        $router->post('/account/login', [Account\AuthController::class, 'login']);
        $router->post('/account/verify-email', [Account\AuthController::class, 'verifyEmail']);
        $router->post('/account/forgot-password', [Account\AuthController::class, 'forgotPassword']);
        $router->post('/account/reset-password', [Account\AuthController::class, 'resetPassword']);

        $router->group('/account', static function (Router $router): void {
            $router->get('', [Account\ProfileController::class, 'show']);
            $router->put('', [Account\ProfileController::class, 'update']);
            $router->put('/password', [Account\ProfileController::class, 'changePassword']);
            $router->post('/logout', [Account\AuthController::class, 'logout']);
            $router->post('/verify-email/resend', [Account\AuthController::class, 'resendVerification']);
            $router->get('/addresses', [Account\AddressController::class, 'index']);
            $router->post('/addresses', [Account\AddressController::class, 'store']);
            $router->put('/addresses/{id:\d+}', [Account\AddressController::class, 'update']);
            $router->delete('/addresses/{id:\d+}', [Account\AddressController::class, 'destroy']);
            $router->get('/orders', [Account\OrderController::class, 'index']);
            $router->get('/orders/{orderNo:[A-Z0-9-]+}', [Account\OrderController::class, 'show']);
            $router->post('/orders/{orderNo:[A-Z0-9-]+}/cancel', [Account\OrderController::class, 'cancel']);
            $router->post('/orders/{orderNo:[A-Z0-9-]+}/returns', [Account\OrderController::class, 'requestReturn']);
            $router->post('/orders/{orderNo:[A-Z0-9-]+}/reviews', [Account\OrderController::class, 'review']);
            $router->get('/wishlist', [Account\WishlistController::class, 'index']);
            $router->get('/wishlist/slugs', [Account\WishlistController::class, 'slugs']);
            $router->put('/wishlist/{slug:[a-z0-9-]+}', [Account\WishlistController::class, 'add']);
            $router->delete('/wishlist/{slug:[a-z0-9-]+}', [Account\WishlistController::class, 'remove']);
        }, [RequireCustomer::class]);

        $router->post('/admin/auth/login', [Admin\AuthController::class, 'login']);

        $router->group('/admin', static function (Router $router): void {
            $router->get('/auth/me', [Admin\AuthController::class, 'me']);
            $router->post('/auth/logout', [Admin\AuthController::class, 'logout']);
            $router->put('/auth/password', [Admin\AuthController::class, 'changePassword']);

            // Orders
            $router->get('/orders', [Admin\OrderController::class, 'index']);
            $router->get('/orders/{id:\d+}', [Admin\OrderController::class, 'show']);
            $router->post('/orders/{id:\d+}/steps', [Admin\OrderController::class, 'step']);
            $router->post('/orders/{id:\d+}/notes', [Admin\OrderController::class, 'note']);
            $router->get('/returns', [Admin\ReturnController::class, 'index']);
            $router->post('/returns/{id:\d+}/{action:approve|reject|receive|refund}', [Admin\ReturnController::class, 'update']);
            $router->get('/customers', [Admin\CustomerController::class, 'index']);
            $router->put('/customers/{id:\d+}', [Admin\CustomerController::class, 'update']);
            $router->get('/reports', [Admin\ReportController::class, 'show']);

            // Marketing
            $router->get('/discount-codes', [Admin\DiscountCodeController::class, 'index']);
            $router->post('/discount-codes', [Admin\DiscountCodeController::class, 'store']);
            $router->put('/discount-codes/{id:\d+}', [Admin\DiscountCodeController::class, 'update']);
            $router->delete('/discount-codes/{id:\d+}', [Admin\DiscountCodeController::class, 'destroy']);
            $router->get('/reviews', [Admin\ReviewController::class, 'index']);
            $router->put('/reviews/{id:\d+}', [Admin\ReviewController::class, 'update']);
            $router->get('/newsletters', [Admin\NewsletterController::class, 'index']);
            $router->post('/newsletters', [Admin\NewsletterController::class, 'store']);
            $router->put('/newsletters/{id:\d+}', [Admin\NewsletterController::class, 'update']);
            $router->delete('/newsletters/{id:\d+}', [Admin\NewsletterController::class, 'destroy']);
            $router->post('/newsletters/{id:\d+}/test', [Admin\NewsletterController::class, 'test']);
            $router->post('/newsletters/{id:\d+}/send', [Admin\NewsletterController::class, 'send']);
            $router->get('/banners', [Admin\BannerController::class, 'index']);
            $router->post('/banners', [Admin\BannerController::class, 'store']);
            $router->put('/banners/{id:\d+}', [Admin\BannerController::class, 'update']);
            $router->delete('/banners/{id:\d+}', [Admin\BannerController::class, 'destroy']);

            // Catalog
            $router->get('/catalog', [Admin\ProductController::class, 'catalog']);
            $router->get('/products', [Admin\ProductController::class, 'index']);
            $router->post('/products', [Admin\ProductController::class, 'store']);
            $router->get('/products/{id:\d+}', [Admin\ProductController::class, 'show']);
            $router->put('/products/{id:\d+}', [Admin\ProductController::class, 'update']);
            $router->delete('/products/{id:\d+}', [Admin\ProductController::class, 'destroy']);
            $router->post('/products/{id:\d+}/colors', [Admin\ProductColorController::class, 'store']);
            $router->put('/product-colors/{id:\d+}', [Admin\ProductColorController::class, 'update']);
            $router->delete('/product-colors/{id:\d+}', [Admin\ProductColorController::class, 'destroy']);
            $router->post('/product-colors/{id:\d+}/stock', [Admin\StockController::class, 'update']);
            $router->get('/products/{id:\d+}/stock-movements', [Admin\StockController::class, 'history']);
            $router->post('/uploads', [Admin\UploadController::class, 'store']);

            $router->get('/departments', [Admin\DepartmentController::class, 'index']);
            $router->post('/departments', [Admin\DepartmentController::class, 'store']);
            $router->put('/departments/{id:\d+}', [Admin\DepartmentController::class, 'update']);
            $router->delete('/departments/{id:\d+}', [Admin\DepartmentController::class, 'destroy']);
            $router->get('/categories', [Admin\CategoryController::class, 'index']);
            $router->post('/categories', [Admin\CategoryController::class, 'store']);
            $router->put('/categories/{id:\d+}', [Admin\CategoryController::class, 'update']);
            $router->delete('/categories/{id:\d+}', [Admin\CategoryController::class, 'destroy']);

            $router->get('/size-charts', [Admin\SizeChartController::class, 'index']);
            $router->post('/size-charts', [Admin\SizeChartController::class, 'store']);
            $router->put('/size-charts/{id:\d+}', [Admin\SizeChartController::class, 'update']);
            $router->delete('/size-charts/{id:\d+}', [Admin\SizeChartController::class, 'destroy']);

            $router->get('/staff', [Admin\StaffController::class, 'index']);
            $router->post('/staff', [Admin\StaffController::class, 'store']);
            $router->put('/staff/{id:\d+}', [Admin\StaffController::class, 'update']);
            $router->post('/staff/{id:\d+}/reset-password', [Admin\StaffController::class, 'resetPassword']);

            $router->get('/settings', [Admin\SettingsController::class, 'index']);
            $router->put('/settings/{group:[a-z_]+}', [Admin\SettingsController::class, 'update']);
        }, [RequireStaff::class]);
    }, [RequireClientKey::class]);
};
