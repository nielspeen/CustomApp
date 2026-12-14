<?php

runCase('sidebar merges from one callback and cached views make no more requests', function () {
    $target = customer('Existing', 'existing@example.com');
    $source = customer();
    $conversation = conversation($source);
    \Option::set('customapp.callback_url', ['1' => 'https://callback.example.test']);
    \Option::set('customapp.secret_key', ['1' => 'test-secret']);
    \Option::set('customapp.signature_header', ['1' => 'X-HelpScout-Signature']);
    \Option::set('customapp.cache_ttl', ['1' => '5']);
    $history = [];
    $mock = new \GuzzleHttp\Handler\MockHandler([
        new \GuzzleHttp\Psr7\Response(200, [], json_encode(['html' => '<b>Sidebar</b>', 'customer' => ['emails' => ['existing@example.com']]])),
    ]);
    $stack = \GuzzleHttp\HandlerStack::create($mock);
    $stack->push(\GuzzleHttp\Middleware::history($history));
    app()->instance(\GuzzleHttp\Client::class, new \GuzzleHttp\Client(['handler' => $stack]));
    $request = \Illuminate\Http\Request::create('/customapp/content?conversation_id='.$conversation->id);
    $request->headers->set('referer', 'https://help.example.test/mailbox/support/drafts/1042');
    $controller = app(\Modules\CustomApp\Http\Controllers\CustomAppController::class);
    $observed = null;
    $hook = function ($json, $conversation, $customer) use (&$observed) {
        $observed = [$conversation->customer_id, $conversation->customer->id, $customer->id];
    };
    \Eventy::addAction('customapp.response', $hook, 20, 3);
    try {
        $first = $controller->content($request);
        $second = $controller->content($request);
        check(str_contains($first->getContent(), '<b>Sidebar</b>') && $second->getContent() === $first->getContent(), $first->getContent());
        check(count($history) === 1, 'extra callback request');
        check($observed === [$target->id, $target->id, $target->id], 'response hook received a deleted contact');
        $sent = $history[0]['request'];
        check($sent->getHeaderLine('X-HelpScout-Signature') === base64_encode(hash_hmac('sha1', (string) $sent->getBody(), 'test-secret', true)), 'callback signature changed');
    } finally {
        \Eventy::removeAction('customapp.response', $hook, 20);
    }
});

runCase('saving one mailbox keeps the other mailboxes\' settings', function () {
    \Option::set('customapp.callback_url', ['1' => 'https://one.example.test']);
    \Option::set('customapp.secret_key', ['1' => 'one-secret']);
    \Option::set('customapp.signature_header', ['1' => 'X-One']);
    \Option::set('customapp.title', ['1' => 'One']);
    \Option::set('customapp.cache_ttl', ['1' => '5']);
    $request = \Illuminate\Http\Request::create('/mailbox/customapp/2', 'POST', ['settings' => [
        'customapp.callback_url' => 'https://two.example.test', 'customapp.secret_key' => 'two-secret', 'customapp.title' => 'Two',
    ]]);
    app(\Modules\CustomApp\Http\Controllers\CustomAppController::class)->mailboxSettingsSave(2, $request);
    check(\Option::get('customapp.callback_url') == ['1' => 'https://one.example.test', '2' => 'https://two.example.test'], json_encode(\Option::get('customapp.callback_url')));
    check(\Option::get('customapp.secret_key') == ['1' => 'one-secret', '2' => 'two-secret'], 'secret keys');
    check(\Option::get('customapp.signature_header') == ['1' => 'X-One', '2' => 'X-FREESCOUT-SIGNATURE'], 'signature headers');
    check(\Option::get('customapp.title') == ['1' => 'One', '2' => 'Two'], 'titles');
    check(\Option::get('customapp.cache_ttl') == ['1' => '5', '2' => '0'], 'cache times');
});

runCase('a cached sidebar cannot bypass conversation access', function () {
    $source = customer();
    $conversation = conversation($source);
    \Cache::put('customapp.conversation.'.$conversation->id, '<b>Private</b>', 5);
    $user = new class extends \App\User {
        public function can($abilities, $arguments = []) { return false; }
    };
    auth()->setUser($user);
    $request = \Illuminate\Http\Request::create('/customapp/content?conversation_id='.$conversation->id);
    $request->headers->set('referer', 'https://help.example.test/conversation/'.$conversation->id);
    try {
        app(\Modules\CustomApp\Http\Controllers\CustomAppController::class)->content($request);
        throw new \RuntimeException('private sidebar was returned');
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
        check($error->getStatusCode() === 403, 'wrong access denial');
    }
});

runCase('malformed conversation IDs do not reach the callback', function () {
    $controller = app(\Modules\CustomApp\Http\Controllers\CustomAppController::class);
    foreach (['conversation_id=support', 'conversation_id[]=1'] as $query) {
        $request = \Illuminate\Http\Request::create('/customapp/content?'.$query);
        $response = $controller->content($request);
        check($response->getContent() === '{"status":"error","msg":"Conversation not found"}', $response->getContent());
    }
});

runCase('sidebar data is rendered as inspector sections, safely', function () {
    $json = json_decode(file_get_contents(__DIR__.'/fixtures/sidebar_v1.json'), true);
    $sidebar = \Modules\CustomApp\Http\Controllers\CustomAppController::sidebarData($json['sidebar']);
    check(count($sidebar['sections']) === 2, 'an empty section was kept');
    check(count($sidebar['sections'][0]['rows'][1]['links']) === 1, 'a javascript: link was kept');
    check($sidebar['sections'][0]['rows'][2]['url'] === '', 'a javascript: url was kept');
    check($sidebar['sections'][0]['rows'][0]['tone'] === '', 'success should be plain text');
    check(\Modules\CustomApp\Http\Controllers\CustomAppController::sidebarData(['version' => 2]) === null, 'unknown version accepted');

    $html = view('customapp::partials/customer', ['title' => '12VPX', 'sidebar' => $sidebar])->render();
    check(str_contains($html, '<h3>12VPX</h3>') && str_contains($html, 'href="https://12vpx.example/backend/clients/123" target="_blank" rel="noopener">Leman Lee</a>'), 'customer heading');
    check(str_contains($html, '<h3>Account</h3>') && !str_contains($html, 'Help Scout'), 'sections');
    check(str_contains($html, 'f-badge--warning') && substr_count($html, 'f-badge--') === 1, 'badges only for warnings');
    check(!str_contains($html, '<script>') && !str_contains($html, '<b>bold</b>') && !str_contains($html, 'javascript:'), 'unescaped remote data');
    check(str_contains($html, 'Speed tests · 2') && str_contains($html, '<details'), 'collapsed section');
});

runCase('a failing payload hook is said in the section and not cached', function () {
    $conversation = conversation(customer());
    \Option::set('customapp.callback_url', ['1' => 'https://callback.example.test']);
    \Option::set('customapp.cache_ttl', ['1' => '5']);
    app()->instance(\GuzzleHttp\Client::class, new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([]))]));
    $hook = function ($payload) { return $payload->missing(); };
    \Eventy::addFilter('customapp.payload', $hook, 99, 1);
    try {
        $request = \Illuminate\Http\Request::create('/customapp/content?conversation_id='.$conversation->id);
        $response = app(\Modules\CustomApp\Http\Controllers\CustomAppController::class)->content($request);
        check($response->getStatusCode() === 200 && str_contains($response->getContent(), 'Callback error: Call to a member function missing() on array'), $response->getContent());
        check(!\Cache::has('customapp.conversation.'.$conversation->id), 'the failure was cached');
    } finally {
        \Eventy::removeFilter('customapp.payload', $hook, 99);
    }
});
