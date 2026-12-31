<div style="display: grid; gap: 1rem; overflow-wrap: anywhere">
    <p>This is done on the machine of the shop, not in the browser: a shop that is broken has no admin pages.</p>
    <p>In the folder of Paymenter:</p>
    <code style="user-select: all">php artisan bloxent:restore {{ $run->isHere() ? $run->path() : '/path/to/'.$run->name }}</code>
    <p>It reads the file to its end first, saves the present state, and changes the database in one step at the end. If something breaks before that, your shop is as it was.</p>
    <p>On a new machine: put in Paymenter and this extension, copy the file there and add <code>--code</code>, so that your extensions and themes come back too. It asks for the key you wrote down.</p>
</div>
