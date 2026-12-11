<?php

use Bit16\EasyMultitenancy\Tests\BroadcastingTestCase;

/*
 * The Echo script with several sockets on one page, the same channel under
 * two names, visits without reload, an app in a folder and authorizations
 * posted with fetch() (see echo-script-cases.mjs, run once).
 */

function echoScriptCases(): array
{
    static $results = null;

    if ($results === null) {
        exec('node '.escapeshellarg(__DIR__.'/echo-script-cases.mjs'), $output, $code);
        $results = json_decode(implode("\n", $output), true);

        if (! is_array($results)) {
            throw new RuntimeException('Node failed: '.implode("\n", $output));
        }
    }

    return $results;
}

it('renames the channels of the page as expected', function (string $case) {
    expect(echoScriptCases()[$case] ?? 'missing')->toBe('ok');
})->with([
    'a second socket keeps receiving a channel the first one left',
    'a socket leaving a channel another socket has under another name leaves it on the server',
    'the same channel under two names is subscribed once on the socket, and left once',
    'the second name of a channel already subscribed to is told it is subscribed',
    'the same channel under two names: events reach both names, leaving one keeps the other',
    'after a visit to another tenant, the events of the first one keep their full name',
    'after a visit to a central page, the events of the tenant keep their full name, and get the name back in it',
    'app in a folder: channels get the tenant, the pages of the folder outside tenants do not',
    'app in a folder named as the tenant: the central page of the folder is not taken for the tenant',
    'an authorization posted as a Request with a FormData body keeps its body, with the channel of the tenant',
    'an authorization posted as a Request with a form body gets the channel of the tenant',
    'a text body without a channel is sent as it is',
])->skip(fn () => ! BroadcastingTestCase::nodeIsAvailableForTests(), 'Node 23+ is needed to run the script.');
