<?php

/*
 * An app answering its API with JSON errors by comparing the path of the
 * request (shouldRenderJsonWhen(fn ($request) => $request->is('api/*'))) keeps
 * doing so in a tenant, where the path starts with the tenant
 * ("acme/api/contacts"). Monica: 401, 422 and 404 of its API and MCP server
 * became redirects to the login page and HTML pages.
 */

beforeEach(function () {
    $this->createTenant('acme');
});

it('answers an unauthenticated request to the api with a json 401', function () {
    $this->get('/acme/api/contacts')
        ->assertUnauthorized()
        ->assertJson(['message' => 'Unauthenticated.']);
});

it('answers an invalid request to the api with the json errors', function () {
    $this->post('/acme/api/contacts')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

it('answers what the api does not find with a json 404', function () {
    $this->get('/acme/api/contacts/42')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json');
});

it('leaves the errors of the pages of the tenant as they are', function () {
    $this->get('/acme/account')->assertRedirect();
});
