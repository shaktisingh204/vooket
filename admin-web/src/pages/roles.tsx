import { useEffect, useMemo, useRef, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Plus, Pencil, Search, X } from 'lucide-react';
import { rolesApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import type { AdminPermission } from '@/typings/models';

type EditorState = {
  id: number | null;
  /** The role's display name (designation) as saved; the title shows the saved name. */
  savedName: string;
  savedDescription: string;
  name: string;
  description: string;
  catalog: AdminPermission[];
  assigned: Set<number>;
};

type RoleSummary = { id: number; name: string; description?: string | null };

const EMPTY_EDITOR: EditorState = { id: null, savedName: '', savedDescription: '', name: '', description: '', catalog: [], assigned: new Set() };

/** "audit_logs" → "Audit logs" for group headings. */
export function moduleLabel(module: string): string {
  const words = module.replace(/[_-]+/g, ' ').trim();
  return words ? words.charAt(0).toUpperCase() + words.slice(1).toLowerCase() : 'General';
}

/** Permissions whose name, key or group match the search (case-insensitive). */
export function filterPermissions(catalog: AdminPermission[], query: string): AdminPermission[] {
  const q = query.trim().toLowerCase();
  if (!q) return catalog;
  return catalog.filter((p) =>
    [p.name, p.slug, p.module ?? '', moduleLabel(p.module ?? '')].some((value) => value.toLowerCase().includes(q)),
  );
}

/** Ticked state of a group: all, none, or some (shown as indeterminate). */
export function groupState(perms: AdminPermission[], assigned: Set<number>): 'all' | 'none' | 'some' {
  const ticked = perms.filter((p) => assigned.has(p.id)).length;
  if (ticked === 0) return 'none';
  return ticked === perms.length ? 'all' : 'some';
}

/** A checkbox that also shows the indeterminate (partly ticked) state. */
function TriStateCheckbox({ state, label, onChange }: { state: 'all' | 'none' | 'some'; label: string; onChange: () => void }) {
  const ref = useRef<HTMLInputElement>(null);
  useEffect(() => {
    if (ref.current) ref.current.indeterminate = state === 'some';
  }, [state]);
  return (
    <input
      ref={ref}
      type="checkbox"
      aria-label={label}
      aria-checked={state === 'some' ? 'mixed' : state === 'all'}
      checked={state === 'all'}
      onChange={onChange}
      className="h-4 w-4 rounded border-ink-300 text-brand-600 accent-brand-600 focus:ring-brand-500"
    />
  );
}

export function RolesPage() {
  const qc = useQueryClient();
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-roles'],
    queryFn: () => rolesApi.list(),
  });

  const [open, setOpen] = useState(false);
  const [loadingEditor, setLoadingEditor] = useState(false);
  /** Set when the permission catalog could not be loaded: Save stays off so it cannot wipe the role's permissions. */
  const [catalogError, setCatalogError] = useState<string | null>(null);
  const [editor, setEditor] = useState<EditorState>(EMPTY_EDITOR);
  const [search, setSearch] = useState('');
  /** Bumped on every open/close so a late catalog response for an earlier role is dropped. */
  const loadSeq = useRef(0);

  const close = () => {
    loadSeq.current += 1;
    setOpen(false);
    setSearch('');
    setLoadingEditor(false);
    setCatalogError(null);
  };

  const createMutation = useMutation({
    mutationFn: async () => {
      const role = await rolesApi.create(editor.name.trim(), editor.description.trim() || null);
      if (editor.assigned.size > 0) {
        await rolesApi.updatePermissions(role.id, [...editor.assigned]);
      }
    },
    onSuccess: () => {
      toast('Role created');
      close();
      void qc.invalidateQueries({ queryKey: ['admin-roles'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Create failed', 'error'),
  });

  const updateMutation = useMutation({
    mutationFn: async (id: number) => {
      const name = editor.name.trim();
      const description = editor.description.trim();
      if (name !== editor.savedName || description !== editor.savedDescription) {
        await rolesApi.update(id, { name, description: description || null });
      }
      // Without the catalog the ticks were never loaded; sending them would remove every permission.
      if (editor.catalog.length > 0) {
        await rolesApi.updatePermissions(id, [...editor.assigned]);
      }
    },
    onSuccess: () => {
      toast('Role saved');
      close();
      void qc.invalidateQueries({ queryKey: ['admin-roles'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  /** Load the permission catalog (and the role's ticks) into the open editor. */
  const loadCatalog = async (role: RoleSummary | null, base: EditorState) => {
    const seq = ++loadSeq.current;
    setLoadingEditor(true);
    setCatalogError(null);
    try {
      // The catalog comes with any role's detail; a new role starts with nothing ticked.
      const seedId = role?.id ?? data?.[0]?.id;
      if (seedId) {
        const detail = await rolesApi.get(seedId);
        if (seq !== loadSeq.current) return;
        setEditor((prev) => ({
          ...prev,
          catalog: detail.permissions,
          assigned: role ? new Set((detail.role.permissions ?? []).map((p) => p.id)) : base.assigned,
        }));
      }
    } catch (err) {
      if (seq !== loadSeq.current) return;
      setCatalogError(err instanceof Error ? err.message : 'Failed to load permissions');
    } finally {
      if (seq === loadSeq.current) setLoadingEditor(false);
    }
  };

  const openEditor = (role: RoleSummary | null) => {
    setOpen(true);
    setSearch('');
    const base: EditorState = {
      ...EMPTY_EDITOR,
      id: role?.id ?? null,
      savedName: role?.name ?? '',
      savedDescription: role?.description ?? '',
      name: role?.name ?? '',
      description: role?.description ?? '',
      assigned: new Set(),
    };
    setEditor(base);
    void loadCatalog(role, base);
  };

  const retryCatalog = () => {
    const role = editor.id === null ? null : { id: editor.id, name: editor.savedName, description: editor.savedDescription };
    void loadCatalog(role, { ...editor, assigned: new Set() });
  };

  const setAssigned = (next: Set<number>) => setEditor((prev) => ({ ...prev, assigned: next }));

  const togglePerm = (id: number) => {
    const next = new Set(editor.assigned);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    setAssigned(next);
  };

  /** Tick (or untick) every permission in the list. */
  const setMany = (perms: AdminPermission[], on: boolean) => {
    const next = new Set(editor.assigned);
    for (const p of perms) {
      if (on) next.add(p.id);
      else next.delete(p.id);
    }
    setAssigned(next);
  };

  const visible = useMemo(() => filterPermissions(editor.catalog, search), [editor.catalog, search]);
  const grouped = useMemo(
    () =>
      visible.reduce<Record<string, AdminPermission[]>>((acc, p) => {
        const m = p.module ?? 'General';
        (acc[m] ??= []).push(p);
        return acc;
      }, {}),
    [visible],
  );
  const searching = search.trim() !== '';
  const allVisibleTicked = visible.length > 0 && visible.every((p) => editor.assigned.has(p.id));

  const nameValid = editor.name.trim() !== '';
  const saving = createMutation.isPending || updateMutation.isPending;

  const save = () => {
    if (!nameValid) return;
    if (editor.id === null) createMutation.mutate();
    else updateMutation.mutate(editor.id);
  };

  return (
    <>
      <PageHeader
        title="Roles & Permissions"
        description="Admin roles and access control"
        actions={
          <Button size="sm" onClick={() => openEditor(null)}>
            <Plus className="h-4 w-4" /> New role
          </Button>
        }
      />

      <div className="grid gap-6 lg:grid-cols-2">
        {isLoading ? (
          <Skeleton className="py-10" />
        ) : isError ? (
          <ErrorState onRetry={() => void refetch()} />
        ) : (
          (data ?? []).map((role) => (
            <Card key={role.id}>
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="font-semibold text-neutral-900">{role.name}</p>
                  {role.description && <p className="text-xs text-neutral-500">{role.description}</p>}
                  <p className="text-xs text-neutral-400">
                    <code className="rounded bg-ink-50 px-1.5 py-0.5">{role.slug}</code>
                    {typeof role.users_count === 'number' && ` · ${role.users_count} user${role.users_count === 1 ? '' : 's'}`}
                    {` · ${(role.permissions ?? []).length} permission${(role.permissions ?? []).length === 1 ? '' : 's'}`}
                  </p>
                </div>
                <div className="flex items-center gap-2">
                  {role.is_system && <StatusBadge status="system" />}
                  <Button size="sm" variant="ghost" aria-label={`Edit ${role.name}`} onClick={() => openEditor(role)}>
                    <Pencil className="h-4 w-4" />
                  </Button>
                </div>
              </div>
              <div className="mt-4 flex flex-wrap gap-1.5">
                {(role.permissions ?? []).map((p) => (
                  <span key={p.id} className="rounded-md bg-ink-50 px-2 py-0.5 font-mono text-[11px] text-neutral-600">
                    {p.slug}
                  </span>
                ))}
              </div>
            </Card>
          ))
        )}
      </div>

      {open && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-black/40" onClick={close} />
          <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="role-editor-title"
            className="relative flex max-h-[85vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-card"
          >
            <div className="border-b border-ink-100 p-6 pb-4">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <h2 id="role-editor-title" className="truncate text-lg font-bold text-neutral-900">
                    {editor.id === null ? 'New role' : `Edit role · ${editor.savedName}`}
                  </h2>
                  <p className="text-xs text-neutral-500">
                    {editor.assigned.size} of {editor.catalog.length} permissions selected
                  </p>
                </div>
                <Button size="sm" variant="ghost" aria-label="Close" onClick={close}>
                  <X className="h-4 w-4" />
                </Button>
              </div>

              <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                  <label htmlFor="role-name" className="mb-1.5 block text-sm font-medium text-neutral-700">
                    Role name (designation)
                  </label>
                  <Input id="role-name" value={editor.name} maxLength={100} onChange={(e) => setEditor({ ...editor, name: e.target.value })} placeholder="e.g. Office Coordinator" />
                  {!nameValid && <p className="mt-1 text-xs text-red-600">Enter a role name.</p>}
                </div>
                <div>
                  <label htmlFor="role-description" className="mb-1.5 block text-sm font-medium text-neutral-700">
                    Description
                  </label>
                  <Input id="role-description" value={editor.description} maxLength={255} onChange={(e) => setEditor({ ...editor, description: e.target.value })} placeholder="What this role is for" />
                </div>
              </div>

              <div className="mt-4 flex flex-wrap items-center gap-2">
                <div className="relative min-w-[12rem] flex-1">
                  <Search className="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" aria-hidden />
                  <Input
                    type="search"
                    aria-label="Search permissions"
                    className="pl-8"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Search permissions by name or key"
                  />
                </div>
                <Button size="sm" variant="outline" disabled={visible.length === 0 || allVisibleTicked} onClick={() => setMany(visible, true)}>
                  {searching ? 'Select all shown' : 'Select all'}
                </Button>
                <Button size="sm" variant="outline" disabled={!visible.some((p) => editor.assigned.has(p.id))} onClick={() => setMany(visible, false)}>
                  {searching ? 'Clear shown' : 'Clear all'}
                </Button>
              </div>
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto p-6 pt-4">
              {loadingEditor ? (
                <Skeleton rows={4} />
              ) : catalogError ? (
                <ErrorState message={`Could not load permissions: ${catalogError}`} onRetry={retryCatalog} className="py-8" />
              ) : editor.catalog.length === 0 ? (
                <p className="rounded-lg bg-ink-50 px-3 py-4 text-sm text-neutral-500">
                  No permission catalog available. Assign roles via the seeded permissions in the database.
                </p>
              ) : visible.length === 0 ? (
                <p className="rounded-lg bg-ink-50 px-3 py-4 text-sm text-neutral-500">No permissions match &ldquo;{search.trim()}&rdquo;.</p>
              ) : (
                <div className="space-y-4">
                  {Object.entries(grouped).map(([module, perms]) => {
                    const state = groupState(perms, editor.assigned);
                    const label = moduleLabel(module);
                    return (
                      <section key={module} aria-label={`${label} permissions`}>
                        <label className="mb-1.5 flex cursor-pointer items-center gap-2">
                          <TriStateCheckbox state={state} label={`Select all ${label}`} onChange={() => setMany(perms, state !== 'all')} />
                          <span className="text-xs font-semibold uppercase tracking-wide text-neutral-500">{label}</span>
                          <span className="text-[11px] text-neutral-400">
                            {perms.filter((p) => editor.assigned.has(p.id)).length}/{perms.length}
                          </span>
                        </label>
                        <div className="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                          {perms.map((p) => (
                            <label key={p.id} className="flex cursor-pointer items-center gap-2 rounded-lg border border-ink-100 px-2.5 py-2 text-sm hover:bg-ink-50/60">
                              <input
                                type="checkbox"
                                checked={editor.assigned.has(p.id)}
                                onChange={() => togglePerm(p.id)}
                                className="h-4 w-4 rounded border-ink-300 text-brand-600 focus:ring-brand-500"
                              />
                              <span>
                                <span className="block text-xs font-medium text-neutral-800">{p.name}</span>
                                <span className="block font-mono text-[10px] text-neutral-400">{p.slug}</span>
                              </span>
                            </label>
                          ))}
                        </div>
                      </section>
                    );
                  })}
                </div>
              )}
            </div>

            <div className="flex justify-end gap-2 border-t border-ink-100 p-4">
              <Button variant="outline" onClick={close}>
                Cancel
              </Button>
              <Button onClick={save} loading={saving} disabled={!nameValid || loadingEditor || catalogError !== null || saving}>
                Save role
              </Button>
            </div>
          </div>
        </div>
      )}
    </>
  );
}
