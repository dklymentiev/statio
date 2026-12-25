-- Silent visits from a search on a Linux computer are looked at again: they are unclear, not probably
-- people. No other visit changes. Until the script has been through them they show as unclear.
UPDATE statio.sessions SET visit_label = NULL
 WHERE visit_label = 'likely' AND channel = 'search' AND os = 'Linux' AND device = 'computer';
