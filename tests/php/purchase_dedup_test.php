<?php

echo "\n# purchase deduplication\n";

$dedup = new HardalPurchaseDeduplicator();

check($dedup->contains('XKBKNABJK', '') === false, 'an empty store has not seen the order');
check($dedup->contains('XKBKNABJK', 'OTHER,XKBKNABJK') === true, 'a stored reference matches');
check($dedup->alreadyRecorded('XKBKNABJK', '', 'XKBKNABJK') === true, 'the session list alone blocks a repeat');
check($dedup->alreadyRecorded('XKBKNABJK', 'XKBKNABJK', '') === true, 'the cookie list alone blocks a repeat');
check($dedup->alreadyRecorded('NEW', 'XKBKNABJK', 'OTHER') === false, 'a different reference is still sent');

$stored = '';
for ($i = 1; $i <= 41; $i++) {
    $stored = $dedup->add('ORD-' . $i, $stored);
}
$ids = $dedup->parse($stored);
check(count($ids) === 40, 'the server list keeps the latest 40 references');
check(!in_array('ORD-1', $ids, true) && in_array('ORD-41', $ids, true), 'the oldest reference is dropped first');
$again = $dedup->add('ORD-41', $stored);
check($again === $stored, 'recording the same reference does not duplicate it');
