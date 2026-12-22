import { router, usePage } from '@inertiajs/react';
import { Compass } from 'lucide-react';
import type { KeyboardEvent } from 'react';
import { useEffect, useId, useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAppearance } from '@/hooks/use-appearance';
import { switchLocale, useTrans } from '@/lib/i18n';
import { edit as editProfile } from '@/routes/profile';
import { select as selectTenant } from '@/routes/tenant';

type Command = {
    id: string;
    label: string;
    group: string;
    run: () => void;
};

/**
 * Ctrl+K (⌘K on a Mac) opens "Go to a page…": a filterable list of
 * everything the user can reach: the permission-filtered navigation,
 * switching business, settings, theme and language (ADR 0019). It finds
 * pages, not records (record search is Phase 3, issue #102). A combobox
 * and listbox, so it works from the keyboard and with a screen reader.
 */
export function CommandPalette() {
    const { navigation, tenant, auth, locale, locales } = usePage().props;
    const { t } = useTrans();
    const { updateAppearance } = useAppearance();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const listId = useId();

    useEffect(() => {
        const onKeyDown = (event: globalThis.KeyboardEvent) => {
            if (
                (event.ctrlKey || event.metaKey) &&
                event.key.toLowerCase() === 'k'
            ) {
                event.preventDefault();
                // Every open starts empty, however it was closed.
                setQuery('');
                setActive(0);
                setOpen((wasOpen) => !wasOpen);
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    const commands = useMemo<Command[]>(() => {
        const go = (href: string) => () => router.visit(href);
        const list: Command[] = navigation.map((item) => ({
            id: `nav:${item.href}`,
            label: item.title,
            group: item.group,
            run: go(item.href),
        }));

        if (tenant || !auth.user?.is_super_admin) {
            list.push({
                id: 'tenant',
                label: t('Switch business'),
                group: t('Go to'),
                run: go(selectTenant().url),
            });
        }

        list.push(
            {
                id: 'settings',
                label: t('Settings'),
                group: t('Go to'),
                run: go(editProfile().url),
            },
            {
                id: 'theme:light',
                label: t('Light theme'),
                group: t('Appearance'),
                run: () => updateAppearance('light'),
            },
            {
                id: 'theme:dark',
                label: t('Dark theme'),
                group: t('Appearance'),
                run: () => updateAppearance('dark'),
            },
            {
                id: 'theme:system',
                label: t('System theme'),
                group: t('Appearance'),
                run: () => updateAppearance('system'),
            },
            ...Object.entries(locales)
                .filter(([code]) => code !== locale)
                .map(([code, name]) => ({
                    id: `locale:${code}`,
                    label: name,
                    group: t('Language'),
                    run: () => switchLocale(code),
                })),
        );

        return list;
    }, [navigation, tenant, auth.user, locale, locales, t, updateAppearance]);

    const needle = query.trim().toLocaleLowerCase();
    const matches = needle
        ? commands.filter((command) =>
              `${command.label} ${command.group}`
                  .toLocaleLowerCase()
                  .includes(needle),
          )
        : commands;
    const selected = Math.min(active, Math.max(matches.length - 1, 0));

    const runCommand = (command: Command | undefined) => {
        if (!command) {
            return;
        }

        onOpenChange(false);
        command.run();
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActive((selected + 1) % Math.max(matches.length, 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive(
                (selected - 1 + matches.length) % Math.max(matches.length, 1),
            );
        } else if (event.key === 'Enter') {
            event.preventDefault();
            runCommand(matches[selected]);
        }
    };

    const onOpenChange = (next: boolean) => {
        setOpen(next);
        setQuery('');
        setActive(0);
    };

    return (
        <>
            <Button
                variant="outline"
                size="sm"
                className="gap-2 text-muted-foreground"
                onClick={() => onOpenChange(true)}
                aria-keyshortcuts="Control+K Meta+K"
            >
                <Compass className="size-4" aria-hidden />
                <span className="hidden sm:inline">{t('Go to a page…')}</span>
                <kbd className="hidden rounded border bg-muted px-1.5 font-mono text-xs sm:inline">
                    Ctrl K
                </kbd>
            </Button>

            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-lg">
                    <DialogTitle className="sr-only">
                        {t('Go to a page')}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {t(
                            'Type to filter, use the arrow keys to choose, and press Enter.',
                        )}
                    </DialogDescription>
                    <div className="flex items-center gap-2 border-b px-3">
                        <Compass
                            className="size-4 text-muted-foreground"
                            aria-hidden
                        />
                        <input
                            autoFocus
                            role="combobox"
                            aria-expanded="true"
                            aria-controls={listId}
                            aria-activedescendant={
                                matches[selected]
                                    ? `${listId}-${selected}`
                                    : undefined
                            }
                            aria-label={t('Page or action to go to')}
                            className="h-12 w-full bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                            placeholder={t('Type a page’s name…')}
                            value={query}
                            onChange={(event) => {
                                setQuery(event.target.value);
                                setActive(0);
                            }}
                            onKeyDown={onKeyDown}
                        />
                    </div>
                    <ul
                        id={listId}
                        role="listbox"
                        aria-label={t('Pages and actions')}
                        className="max-h-80 overflow-y-auto p-2"
                    >
                        {matches.length === 0 && (
                            <li className="px-3 py-6 text-center text-sm text-muted-foreground">
                                {t('Nothing matches “:query”.', { query })}
                            </li>
                        )}
                        {matches.map((command, index) => (
                            <li
                                key={command.id}
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={index === selected}
                                className="flex cursor-pointer items-center justify-between rounded-md px-3 py-2 text-sm aria-selected:bg-accent aria-selected:text-accent-foreground"
                                onMouseMove={() => setActive(index)}
                                onClick={() => runCommand(command)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        runCommand(command);
                                    }
                                }}
                            >
                                <span>{command.label}</span>
                                <span className="text-xs text-muted-foreground">
                                    {command.group}
                                </span>
                            </li>
                        ))}
                    </ul>
                </DialogContent>
            </Dialog>
        </>
    );
}
