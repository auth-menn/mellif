<?php

use App\Mail\OrderPaymentConfirmed;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

it('forbids non-admin users from the admin area', function () {
    $this->actingAs(User::factory()->create())->get(route('admin.dashboard'))->assertForbidden();
});

it('limits the admin order list to the fields shown in its table', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $customer = User::factory()->create();
    $order = Order::query()->create([
        'user_id' => $customer->id,
        'order_number' => 'MLF-ADMIN-ORDER-LIST',
        'recipient_name' => 'Customer',
        'phone' => '081234567890',
        'address' => 'Surabaya',
        'shipping_courier' => 'JNE',
        'shipping_cost' => 18000,
        'payment_method' => 'QRIS',
        'subtotal' => 100000,
        'total' => 118000,
        'status' => 'pending_payment',
        'qris_string' => str_repeat('Q', 10000),
    ]);

    $this->actingAs($admin)->get(route('admin.orders.index'))
        ->assertInertia(fn ($page) => $page
            ->where('orders.data.0.id', $order->id)
            ->where('orders.data.0.order_number', 'MLF-ADMIN-ORDER-LIST')
            ->where('orders.data.0.user.name', $customer->name)
            ->missing('orders.data.0.address')
            ->missing('orders.data.0.qris_string'));
});

it('creates a product with ordered uploaded images and variants', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);

    $response = $this->actingAs($admin)->post(route('admin.products.store'), [
        'category_id' => $category->id,
        'name' => 'Studio Tee',
        'description' => 'Cotton tee',
        'price' => 199000,
        'weight' => 620,
        'discount_percent' => 15,
        'is_active' => 1,
        'is_featured' => 1,
        'variants' => [['size' => 'M', 'stock' => 5], ['size' => 'L', 'stock' => 3]],
        'images' => [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('back.png')],
        'image_orders' => [1, 0],
    ]);

    $product = Product::query()->where('name', 'Studio Tee')->firstOrFail();
    $response->assertRedirect(route('admin.products.index'));
    expect($product->images()->orderBy('sort_order')->first()?->path)->toStartWith('products/');
    expect($product->variants()->count())->toBe(2);
    Storage::disk('public')->assertExists($product->images()->firstOrFail()->path);
});

it('preserves the submitted variant order when editing and displays it in the storefront', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'name' => 'Ordered Tee',
        'slug' => 'ordered-tee',
        'description' => 'A tee with ordered sizes',
        'price' => 100000,
        'weight' => 500,
        'is_active' => true,
    ]);

    ProductVariant::query()->create(['product_id' => $product->id, 'size' => 'M', 'stock' => 1]);
    ProductVariant::query()->create(['product_id' => $product->id, 'size' => 'S', 'stock' => 1]);
    ProductVariant::query()->create(['product_id' => $product->id, 'size' => 'L', 'stock' => 1]);
    ProductVariant::query()->create(['product_id' => $product->id, 'size' => 'XL', 'stock' => 1]);

    $this->actingAs($admin)->put(route('admin.products.update', $product), [
        'category_id' => $category->id,
        'name' => $product->name,
        'description' => $product->description,
        'price' => $product->price,
        'weight' => $product->weight,
        'is_active' => true,
        'is_featured' => false,
        'variants' => [
            ['size' => 'S', 'stock' => 1],
            ['size' => 'M', 'stock' => 1],
            ['size' => 'L', 'stock' => 1],
            ['size' => 'XL', 'stock' => 1],
        ],
    ])->assertRedirect(route('admin.products.index'));

    expect($product->fresh()->variants->pluck('size')->all())->toBe(['S', 'M', 'L', 'XL']);

    $this->get(route('shop.show', $product->slug))
        ->assertInertia(fn ($page) => $page
            ->where('product.variants.0.size', 'S')
            ->where('product.variants.1.size', 'M')
            ->where('product.variants.2.size', 'L')
            ->where('product.variants.3.size', 'XL'));
});

it('saves an empty variant stock as zero and shows the product as sold out', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);

    $this->actingAs($admin)->post(route('admin.products.store'), [
        'category_id' => $category->id,
        'name' => 'Unstocked Tee',
        'description' => 'A tee with no stock entered',
        'price' => 100000,
        'weight' => 500,
        'is_active' => 1,
        'is_featured' => 0,
        'variants' => [['size' => 'S', 'stock' => '']],
    ])->assertRedirect(route('admin.products.index'));

    $product = Product::query()->where('name', 'Unstocked Tee')->firstOrFail();

    expect($product->variants()->firstOrFail()->stock)->toBe(0);

    $this->get(route('shop.index'))
        ->assertInertia(fn ($page) => $page
            ->where('products.data.0.name', 'Unstocked Tee')
            ->where('products.data.0.stock', 0));
});

it('removes deselected product images when replacing them with new uploads', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'name' => 'Studio Tee',
        'slug' => 'studio-tee',
        'description' => 'Cotton tee',
        'price' => 199000,
        'weight' => 620,
        'is_active' => true,
    ]);
    Storage::disk('public')->put('products/old.jpg', 'old image');
    $oldImage = $product->images()->create(['path' => 'products/old.jpg', 'sort_order' => 0]);

    $this->actingAs($admin)->put(route('admin.products.update', $product), [
        'category_id' => $category->id,
        'name' => $product->name,
        'description' => $product->description,
        'price' => $product->price,
        'weight' => $product->weight,
        'is_active' => true,
        'is_featured' => false,
        'variants' => [['size' => 'M', 'stock' => 5]],
        'sync_existing_images' => true,
        'images' => [UploadedFile::fake()->image('replacement.jpg')],
        'image_orders' => [0],
    ])->assertRedirect(route('admin.products.index'));

    $images = $product->images()->get();
    expect($images)->toHaveCount(1);
    $newImage = $images->firstOrFail();
    expect($newImage->path)->not->toBe('products/old.jpg');
    $this->assertDatabaseMissing('product_images', ['id' => $oldImage->id]);
    Storage::disk('public')->assertMissing('products/old.jpg');
    Storage::disk('public')->assertExists($newImage->path);
});

it('zeros stock for removed variants that are referenced by order history', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $buyer = User::factory()->create();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'name' => 'Studio Tee',
        'slug' => 'studio-tee',
        'description' => 'Cotton tee',
        'price' => 199000,
        'weight' => 620,
        'is_active' => true,
    ]);
    $removedVariant = ProductVariant::query()->create([
        'product_id' => $product->id,
        'size' => 'M',
        'stock' => 5,
    ]);
    $order = Order::query()->create([
        'user_id' => $buyer->id,
        'order_number' => 'MLF-TEST-VARIANT',
        'recipient_name' => 'Buyer',
        'phone' => '0812345678',
        'address' => 'Jakarta',
        'shipping_courier' => 'JNE',
        'shipping_cost' => 18000,
        'payment_method' => 'QRIS',
        'subtotal' => 199000,
        'total' => 217000,
    ]);
    $order->items()->create([
        'product_id' => $product->id,
        'variant_id' => $removedVariant->id,
        'product_name' => $product->name,
        'size' => 'M',
        'qty' => 1,
        'unit_price' => 199000,
    ]);

    $this->actingAs($admin)->put(route('admin.products.update', $product), [
        'category_id' => $category->id,
        'name' => $product->name,
        'description' => $product->description,
        'price' => $product->price,
        'weight' => $product->weight,
        'is_active' => true,
        'is_featured' => false,
        'variants' => [['size' => 'L', 'stock' => 0]],
    ])->assertRedirect(route('admin.products.index'));

    expect($removedVariant->fresh()->stock)->toBe(0);

    $this->get(route('shop.index'))
        ->assertInertia(fn ($page) => $page
            ->where('products.data.0.stock', 0));
});

it('restores order stock only once when rejecting an order', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $buyer = User::factory()->create();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);
    $product = Product::query()->create([
        'category_id' => $category->id, 'name' => 'Tee', 'slug' => 'tee',
        'description' => 'Cotton', 'price' => 100000, 'is_active' => true,
    ]);
    $variant = ProductVariant::query()->create(['product_id' => $product->id, 'size' => 'M', 'stock' => 2]);
    $order = Order::query()->create([
        'user_id' => $buyer->id, 'order_number' => 'MLF-TEST-000001', 'recipient_name' => 'Buyer',
        'phone' => '0812345678', 'address' => 'Jakarta', 'shipping_courier' => 'JNE',
        'shipping_cost' => 18000, 'payment_method' => 'QRIS', 'subtotal' => 100000,
        'total' => 118000, 'status' => 'pending_payment',
    ]);
    $order->items()->create([
        'product_id' => $product->id, 'variant_id' => $variant->id, 'product_name' => $product->name,
        'size' => 'M', 'qty' => 2, 'unit_price' => 50000,
    ]);

    $this->actingAs($admin)->patch(route('admin.orders.update', $order), ['status' => 'rejected'])->assertRedirect();
    expect($variant->fresh()->stock)->toBe(4);
    $this->patch(route('admin.orders.update', $order), ['status' => 'cancelled'])->assertUnprocessable();
    expect($variant->fresh()->stock)->toBe(4);
});

it('manually confirms an expired QRIS payment and settles stock and cart once', function () {
    Mail::fake();
    $admin = User::factory()->create(['is_admin' => true]);
    $buyer = User::factory()->create();
    $category = Category::query()->create(['name' => 'Manual QRIS', 'slug' => 'manual-qris']);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'name' => 'Manual QRIS Tee',
        'slug' => 'manual-qris-tee',
        'description' => 'Cotton',
        'price' => 100000,
        'is_active' => true,
    ]);
    $variant = ProductVariant::query()->create(['product_id' => $product->id, 'size' => 'M', 'stock' => 5]);
    $order = Order::query()->create([
        'user_id' => $buyer->id,
        'order_number' => 'MLF-MANUAL-QRIS-001',
        'recipient_name' => $buyer->name,
        'phone' => '08123456789',
        'address' => 'Jakarta',
        'shipping_courier' => 'JNE',
        'shipping_cost' => 18000,
        'payment_method' => 'QRIS',
        'payment_method_code' => 'qris',
        'subtotal' => 200000,
        'total' => 218000,
        'status' => 'pending_payment',
        'stock_deducted' => false,
        'qrisly_history_id' => 8801,
        'qris_payment_status' => 'expired',
    ]);
    $order->items()->create([
        'product_id' => $product->id,
        'variant_id' => $variant->id,
        'product_name' => $product->name,
        'size' => 'M',
        'qty' => 2,
        'unit_price' => 100000,
    ]);
    CartItem::query()->create([
        'user_id' => $buyer->id,
        'product_variant_id' => $variant->id,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.orders.update', $order), ['status' => 'processing'])
        ->assertRedirect();
    $this->patch(route('admin.orders.update', $order), ['status' => 'processing'])->assertRedirect();

    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'status' => 'processing',
        'qris_payment_status' => 'paid',
        'stock_deducted' => true,
    ]);
    expect($variant->fresh()->stock)->toBe(3);
    $this->assertDatabaseMissing('cart_items', [
        'user_id' => $buyer->id,
        'product_variant_id' => $variant->id,
    ]);
    Mail::assertQueued(OrderPaymentConfirmed::class, 2);
});

it('does not let customers manually confirm QRIS payments', function () {
    $buyer = User::factory()->create();
    $order = Order::query()->create([
        'user_id' => $buyer->id,
        'order_number' => 'MLF-MANUAL-QRIS-FORBIDDEN',
        'recipient_name' => $buyer->name,
        'phone' => '08123456789',
        'address' => 'Jakarta',
        'shipping_courier' => 'JNE',
        'shipping_cost' => 18000,
        'payment_method' => 'QRIS',
        'payment_method_code' => 'qris',
        'subtotal' => 100000,
        'total' => 118000,
        'status' => 'pending_payment',
        'qris_payment_status' => 'expired',
    ]);

    $this->actingAs($buyer)
        ->patch(route('admin.orders.update', $order), ['status' => 'processing'])
        ->assertForbidden();
});

it('keeps paid QRIS orders with insufficient stock in manual review', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $buyer = User::factory()->create();
    $order = Order::query()->create([
        'user_id' => $buyer->id,
        'order_number' => 'MLF-MANUAL-QRIS-STOCK-REVIEW',
        'recipient_name' => $buyer->name,
        'phone' => '08123456789',
        'address' => 'Jakarta',
        'shipping_courier' => 'JNE',
        'shipping_cost' => 18000,
        'payment_method' => 'QRIS',
        'payment_method_code' => 'qris',
        'subtotal' => 100000,
        'total' => 118000,
        'status' => 'paid',
        'qris_payment_status' => 'paid',
        'stock_deducted' => false,
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.orders.update', $order), ['status' => 'processing'])
        ->assertUnprocessable();

    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'status' => 'paid',
        'qris_payment_status' => 'paid',
        'stock_deducted' => false,
    ]);
});

it('updates the legacy home hero image', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();

    $this->actingAs($admin)->put(route('admin.home-settings.update'), [
        'hero_image' => UploadedFile::fake()->image('hero.webp'),
    ])->assertRedirect();

    $heroImagePath = StoreSetting::query()->where('key', 'hero_image')->value('value');

    expect($heroImagePath)->toBeString();
    Storage::disk('public')->assertExists($heroImagePath);
});

it('stores multiple home videos and page two images for the storefront', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();

    $this->actingAs($admin)->put(route('admin.home-settings.update'), [
        'hero_videos' => [
            UploadedFile::fake()->create('campaign-one.mp4', 100, 'video/mp4'),
            UploadedFile::fake()->create('campaign-two.webm', 100, 'video/webm'),
        ],
        'page2_images' => [
            UploadedFile::fake()->image('look-one.jpg', 1672, 941),
            UploadedFile::fake()->image('look-two.webp', 1200, 800),
        ],
    ])->assertRedirect();

    $heroVideos = json_decode(StoreSetting::query()->where('key', 'home_page1_videos')->value('value'), true, flags: JSON_THROW_ON_ERROR);
    $page2Images = json_decode(StoreSetting::query()->where('key', 'home_page2_images')->value('value'), true, flags: JSON_THROW_ON_ERROR);

    expect($heroVideos)->toHaveCount(2)
        ->and($page2Images)->toHaveCount(2);

    foreach ([...$heroVideos, ...array_column($page2Images, 'path')] as $path) {
        Storage::disk('public')->assertExists($path);
    }

    $this->get(route('home'))->assertInertia(fn ($page) => $page
        ->has('heroVideos', 2)
        ->has('productSlides', 2)
        ->where('productSlides.0.width', 1672)
        ->where('productSlides.0.height', 941)
        ->where('productSlides.1.width', 1200)
        ->where('productSlides.1.height', 800));
});

it('accepts CMS media larger than the former per-file upload limits', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $category = Category::query()->create(['name' => 'T-Shirt', 'slug' => 't-shirt']);

    $this->actingAs($admin)->put(route('admin.home-settings.update'), [
        'page2_images' => [UploadedFile::fake()->image('large-page.jpg')->size(5121)],
        'hero_image' => UploadedFile::fake()->image('large-hero.jpg')->size(5121),
    ])->assertRedirect();

    $this->actingAs($admin)->post(route('admin.products.store'), [
        'category_id' => $category->id,
        'name' => 'Large Image Product',
        'description' => 'Product with a large image',
        'price' => 100000,
        'weight' => 500,
        'is_active' => 1,
        'is_featured' => 0,
        'variants' => [['size' => 'M', 'stock' => 1]],
        'images' => [UploadedFile::fake()->image('large-product.jpg')->size(4097)],
    ])->assertRedirect(route('admin.products.index'));

    $product = Product::query()->where('name', 'Large Image Product')->firstOrFail();

    expect($product->images)->toHaveCount(1);
    Storage::disk('public')->assertExists($product->images->firstOrFail()->path);
});

it('removes selected home media and keeps the rest', function () {
    Storage::fake('public');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $videoPaths = ['storefront/home/videos/one.mp4', 'storefront/home/videos/two.mp4'];
    $imagePaths = ['storefront/home/images/one.jpg', 'storefront/home/images/two.jpg'];

    foreach ([...$videoPaths, ...$imagePaths] as $path) {
        Storage::disk('public')->put($path, 'media');
    }

    StoreSetting::query()->create(['key' => 'home_page1_videos', 'value' => json_encode($videoPaths, JSON_THROW_ON_ERROR)]);
    StoreSetting::query()->create(['key' => 'home_page2_images', 'value' => json_encode($imagePaths, JSON_THROW_ON_ERROR)]);

    $this->actingAs($admin)->put(route('admin.home-settings.update'), [
        'remove_hero_video_indexes' => [0],
        'remove_page2_image_indexes' => [1],
    ])->assertRedirect();

    expect(json_decode(StoreSetting::query()->where('key', 'home_page1_videos')->value('value'), true, flags: JSON_THROW_ON_ERROR))
        ->toBe([$videoPaths[1]])
        ->and(array_column(json_decode(StoreSetting::query()->where('key', 'home_page2_images')->value('value'), true, flags: JSON_THROW_ON_ERROR), 'path'))
        ->toBe([$imagePaths[0]]);

    Storage::disk('public')->assertMissing($videoPaths[0]);
    Storage::disk('public')->assertMissing($imagePaths[1]);
    Storage::disk('public')->assertExists($videoPaths[1]);
    Storage::disk('public')->assertExists($imagePaths[0]);
});

it('rejects unsupported files for home video and image uploads', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();

    $this->actingAs($admin)->put(route('admin.home-settings.update'), [
        'hero_videos' => [UploadedFile::fake()->image('not-a-video.png')],
        'page2_images' => [UploadedFile::fake()->create('not-an-image.txt', 10, 'text/plain')],
    ])->assertSessionHasErrors(['hero_videos.0', 'page2_images.0']);
});
