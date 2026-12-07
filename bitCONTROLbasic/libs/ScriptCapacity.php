<?php

declare(strict_types=1);

namespace Bition\Software\BitControl;

/** Reads how much of Symcon's script thread pool is free. */
final class ScriptCapacity
{
    /**
     * The pool size minus the threads with a start time, which are busy. The
     * caller's own thread counts as busy. While a thread is idle, Symcon's
     * queue holds no waiting script. The figure is a snapshot: another script
     * may take the thread before the caller uses it.
     */
    public static function freeThreads(): int
    {
        $free = (int)IPS_GetOption('ThreadCount');
        foreach (IPS_GetScriptThreadList() as $threadID) {
            if (IPS_GetScriptThread($threadID)['StartTime'] > 0) {
                $free--;
            }
        }

        return $free;
    }
}
