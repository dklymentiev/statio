-- Silent visits are looked at again: some are probably people, some are programs that come in crowds
-- from one network. Visits of people and of automation keep their label. Until the script has
-- been through them, a visit without a label is shown as unclear.
UPDATE statio.sessions SET visit_label = NULL WHERE visit_label = 'unclear';
