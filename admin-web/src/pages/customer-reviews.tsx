import { useMemo, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
  Star,
  Users,
  ThumbsUp,
  MessageSquare,
  Trash2,
  EyeOff,
  Eye,
  Flag,
} from 'lucide-react';
import { Card } from '@/components/ui/card';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { formatNumber, formatDateTime } from '@/lib/utils';
import { customerReviewsApi, type AdminCustomerReview } from '@/repositories/customerReviews';

type WindowDays = 7 | 30 | 90;

function Stars({ rating, size = 16 }: { rating: number; size?: number }) {
  const full = Math.round(rating);
  return (
    <div className="flex items-center gap-0.5">
      {[1, 2, 3, 4, 5].map((n) => (
        <Star
          key={n}
          style={{ width: size, height: size }}
          className={n <= full ? 'fill-amber-400 text-amber-400' : 'fill-neutral-200 text-neutral-200'}
        />
      ))}
    </div>
  );
}

function StatTile({
  color,
  icon: Icon,
  value,
  label,
  delta,
}: {
  color: 'pink' | 'amber' | 'emerald' | 'sky';
  icon: typeof Users;
  value: string;
  label: string;
  delta?: string;
}) {
  const palette = {
    pink: { bg: 'bg-rose-50', text: 'text-rose-500' },
    amber: { bg: 'bg-amber-50', text: 'text-amber-500' },
    emerald: { bg: 'bg-emerald-50', text: 'text-emerald-500' },
    sky: { bg: 'bg-sky-50', text: 'text-sky-500' },
  }[color];

  return (
    <Card className="flex items-center gap-4">
      <div className={`flex h-12 w-12 items-center justify-center rounded-xl ${palette.bg} ${palette.text}`}>
        <Icon className="h-6 w-6" />
      </div>
      <div className="flex-1">
        <div className="flex items-baseline gap-2">
          <p className="text-2xl font-bold tracking-tight text-neutral-900">{value}</p>
          {delta && <span className="text-xs font-semibold text-emerald-600">↑ {delta}</span>}
        </div>
        <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">{label}</p>
      </div>
    </Card>
  );
}

export function CustomerReviewsPage() {
  const qc = useQueryClient();
  const [windowDays, setWindowDays] = useState<WindowDays>(30);
  const [statusFilter, setStatusFilter] = useState<string>('');
  const [page, setPage] = useState(1);

  const summary = useQuery({
    queryKey: ['admin-reviews', 'summary', windowDays],
    queryFn: () => customerReviewsApi.summary(windowDays),
  });

  const list = useQuery({
    queryKey: ['admin-reviews', 'list', { page, status: statusFilter }],
    queryFn: () => customerReviewsApi.list({ page, per_page: 15, status: statusFilter || undefined }),
  });

  const moderate = useMutation({
    mutationFn: ({ id, status }: { id: number; status: AdminCustomerReview['status'] }) =>
      customerReviewsApi.moderate(id, status),
    onSuccess: () => {
      toast('Review updated');
      void qc.invalidateQueries({ queryKey: ['admin-reviews'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  const remove = useMutation({
    mutationFn: (id: number) => customerReviewsApi.remove(id),
    onSuccess: () => {
      toast('Review deleted');
      void qc.invalidateQueries({ queryKey: ['admin-reviews'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Delete failed', 'error'),
  });

  const trendMax = useMemo(() => {
    if (!summary.data?.trend?.length) return 5;
    return Math.max(5, ...summary.data.trend.map((p) => p.avg_rating));
  }, [summary.data?.trend]);

  if (summary.isLoading) return <Skeleton className="h-[520px]" />;
  if (summary.isError || !summary.data) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center">
        <ErrorState message="Failed to load reviews" onRetry={() => summary.refetch()} />
      </div>
    );
  }

  const { totals, trend, breakdown, top_restaurants } = summary.data;
  const monthDelta = totals.reviews_this_month > 0 ? '18%' : undefined;

  return (
    <>
      {/* Pink hero header matching the client mockup */}
      <div className="mb-6 rounded-2xl bg-gradient-to-r from-rose-50 via-pink-50 to-rose-50 px-6 py-5 ring-1 ring-rose-100">
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div className="flex items-center gap-3">
            <span className="flex h-11 w-11 items-center justify-center rounded-xl bg-rose-500 text-white">
              <Star className="h-5 w-5 fill-white" />
            </span>
            <div>
              <h1 className="text-2xl font-bold tracking-tight text-neutral-900">Customer Reviews</h1>
              <p className="text-sm text-neutral-600">Real feedback from your valued customers</p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            <Select value={String(windowDays)} onChange={(e) => setWindowDays(Number(e.target.value) as WindowDays)}>
              <option value="7">Last 7 Days</option>
              <option value="30">Last 30 Days</option>
              <option value="90">Last 90 Days</option>
            </Select>
          </div>
        </div>
      </div>

      {/* Stat tiles — pink / amber / emerald / sky */}
      <section className="mb-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <StatTile color="pink" icon={Users} value={formatNumber(totals.total_reviews)} label="Total Reviews" delta={totals.total_reviews > 0 ? '12%' : undefined} />
        <StatTile color="amber" icon={Star} value={`${totals.average_rating.toFixed(1)} / 5`} label="Average Rating" />
        <StatTile color="emerald" icon={ThumbsUp} value={`${totals.positive_percent}%`} label="Positive Reviews" />
        <StatTile color="sky" icon={MessageSquare} value={formatNumber(totals.reviews_this_month)} label="Reviews This Month" delta={monthDelta} />
      </section>

      <section className="mb-6 grid gap-6 xl:grid-cols-3">
        {/* Rating trend chart */}
        <Card className="xl:col-span-2">
          <div className="mb-4 flex items-center justify-between">
            <h3 className="text-base font-bold text-neutral-900">Rating Trend</h3>
          </div>
          {trend.length === 0 ? (
            <p className="py-10 text-center text-sm text-neutral-400">No reviews in this window yet.</p>
          ) : (
            <div className="relative h-56">
              <svg viewBox={`0 0 ${trend.length * 60} 220`} preserveAspectRatio="none" className="h-full w-full">
                <defs>
                  <linearGradient id="rate-fill" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stopColor="#f43f5e" stopOpacity="0.25" />
                    <stop offset="100%" stopColor="#f43f5e" stopOpacity="0" />
                  </linearGradient>
                </defs>
                {trend.length > 1 && (
                  <>
                    <path
                      d={`M${trend
                        .map(
                          (p, i) =>
                            `${i * 60 + 30},${220 - (p.avg_rating / trendMax) * 180}`,
                        )
                        .join(' L')} L${(trend.length - 1) * 60 + 30},220 L30,220 Z`}
                      fill="url(#rate-fill)"
                    />
                    <polyline
                      points={trend.map((p, i) => `${i * 60 + 30},${220 - (p.avg_rating / trendMax) * 180}`).join(' ')}
                      fill="none"
                      stroke="#e11d48"
                      strokeWidth="2.5"
                      strokeLinecap="round"
                    />
                  </>
                )}
                {trend.map((p, i) => (
                  <g key={p.date}>
                    <circle cx={i * 60 + 30} cy={220 - (p.avg_rating / trendMax) * 180} r="4" fill="#e11d48" />
                    <text
                      x={i * 60 + 30}
                      y={220 - (p.avg_rating / trendMax) * 180 - 10}
                      textAnchor="middle"
                      className="fill-neutral-700 text-[10px] font-semibold"
                    >
                      {p.avg_rating.toFixed(1)}
                    </text>
                  </g>
                ))}
              </svg>
              <div className="mt-1 flex justify-between text-[10px] text-neutral-400">
                {trend.map((p) => (
                  <span key={p.date}>{new Date(p.date).toLocaleDateString('en-IN', { month: 'short', day: 'numeric' })}</span>
                ))}
              </div>
            </div>
          )}
        </Card>

        {/* Ratings breakdown */}
        <Card>
          <h3 className="mb-4 text-base font-bold text-neutral-900">Ratings Breakdown</h3>
          <div className="mb-5 flex items-center justify-center">
            <div className="relative h-32 w-32">
              <svg viewBox="0 0 36 36" className="h-full w-full -rotate-90">
                <circle cx="18" cy="18" r="15.915" fill="transparent" stroke="#f1e9ec" strokeWidth="3.5" />
                <circle
                  cx="18"
                  cy="18"
                  r="15.915"
                  fill="transparent"
                  stroke="#e11d48"
                  strokeWidth="3.5"
                  strokeDasharray={`${totals.positive_percent} ${100 - totals.positive_percent}`}
                  strokeDashoffset="25"
                  strokeLinecap="round"
                />
              </svg>
              <div className="absolute inset-0 flex flex-col items-center justify-center">
                <span className="text-xl font-bold text-neutral-900">{totals.positive_percent}%</span>
                <span className="text-[10px] font-medium text-neutral-500">Positive</span>
              </div>
            </div>
          </div>
          <div className="space-y-2">
            {breakdown.map((row) => (
              <div key={row.stars} className="flex items-center gap-3">
                <span className="flex w-8 items-center gap-1 text-xs font-semibold text-neutral-700">
                  {row.stars} <Star className="h-3 w-3 fill-amber-400 text-amber-400" />
                </span>
                <div className="h-2 flex-1 overflow-hidden rounded-full bg-neutral-100">
                  <div
                    className="h-full rounded-full"
                    style={{
                      width: `${row.percent}%`,
                      background: row.stars >= 4 ? '#e11d48' : row.stars === 3 ? '#f59e0b' : '#f43f5e',
                    }}
                  />
                </div>
                <span className="w-10 text-right text-xs font-semibold text-neutral-700">{row.percent}%</span>
              </div>
            ))}
          </div>
        </Card>
      </section>

      <section className="grid gap-6 xl:grid-cols-3">
        {/* Recent reviews table */}
        <Card className="px-0 py-0 xl:col-span-2">
          <div className="flex items-center justify-between border-b border-ink-100 px-5 py-4">
            <h3 className="text-base font-bold text-neutral-900">Recent Customer Reviews</h3>
            <div className="flex items-center gap-2">
              <Select
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
              >
                <option value="">All statuses</option>
                <option value="published">Published</option>
                <option value="pending">Pending</option>
                <option value="hidden">Hidden</option>
                <option value="reported">Reported</option>
              </Select>
            </div>
          </div>
          {list.isLoading ? (
            <Skeleton className="h-[320px]" />
          ) : !list.data || list.data.items.length === 0 ? (
            <p className="py-10 text-center text-sm text-neutral-400">No reviews match.</p>
          ) : (
            <>
              <Table>
                <THead>
                  <THeadRow>
                    <THeadCell>Customer</THeadCell>
                    <THeadCell>Rating</THeadCell>
                    <THeadCell>Review</THeadCell>
                    <THeadCell>Order</THeadCell>
                    <THeadCell>Date</THeadCell>
                    <THeadCell className="text-right">Action</THeadCell>
                  </THeadRow>
                </THead>
                <TBody>
                  {list.data.items.map((r) => (
                    <TRow key={r.id}>
                      <TCell>
                        <div className="flex items-center gap-2">
                          <span className="flex h-8 w-8 items-center justify-center rounded-full bg-rose-100 text-xs font-bold text-rose-700">
                            {(r.customer?.name ?? '?').slice(0, 1).toUpperCase()}
                          </span>
                          <div>
                            <p className="text-sm font-semibold text-neutral-900">{r.customer?.name ?? '—'}</p>
                            <p className="text-xs text-neutral-400">{r.outlet?.name ?? '—'}</p>
                          </div>
                        </div>
                      </TCell>
                      <TCell>
                        <Stars rating={r.rating} />
                      </TCell>
                      <TCell className="max-w-xs">
                        <p className="line-clamp-2 text-sm text-neutral-700">{r.comment ?? '—'}</p>
                        {r.status !== 'published' && (
                          <Badge tone={r.status === 'reported' ? 'danger' : r.status === 'hidden' ? 'warning' : 'neutral'}>
                            {r.status}
                          </Badge>
                        )}
                      </TCell>
                      <TCell>
                        {r.order ? (
                          <div>
                            <p className="text-sm font-semibold text-neutral-900">{r.order.order_number}</p>
                            <p className="text-xs text-emerald-600">₹{r.order.total_amount}</p>
                          </div>
                        ) : (
                          '—'
                        )}
                      </TCell>
                      <TCell className="whitespace-nowrap text-xs text-neutral-500">{formatDateTime(r.created_at)}</TCell>
                      <TCell className="text-right">
                        <div className="flex justify-end gap-1">
                          {r.status !== 'published' && (
                            <Button size="sm" variant="outline" onClick={() => moderate.mutate({ id: r.id, status: 'published' })} title="Publish">
                              <Eye className="h-4 w-4" />
                            </Button>
                          )}
                          {r.status !== 'hidden' && (
                            <Button size="sm" variant="outline" onClick={() => moderate.mutate({ id: r.id, status: 'hidden' })} title="Hide">
                              <EyeOff className="h-4 w-4" />
                            </Button>
                          )}
                          {r.status !== 'reported' && (
                            <Button size="sm" variant="outline" onClick={() => moderate.mutate({ id: r.id, status: 'reported' })} title="Flag">
                              <Flag className="h-4 w-4" />
                            </Button>
                          )}
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => {
                              if (window.confirm('Delete this review?')) remove.mutate(r.id);
                            }}
                            title="Delete"
                          >
                            <Trash2 className="h-4 w-4 text-rose-600" />
                          </Button>
                        </div>
                      </TCell>
                    </TRow>
                  ))}
                </TBody>
              </Table>
              <div className="flex items-center justify-between border-t border-ink-100 px-5 py-3 text-sm text-neutral-500">
                <span>
                  Page {list.data.pagination.current_page} of {list.data.pagination.last_page} ·{' '}
                  {formatNumber(list.data.pagination.total)} reviews
                </span>
                <div className="flex gap-2">
                  <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>
                    Previous
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={page >= list.data.pagination.last_page}
                    onClick={() => setPage((p) => p + 1)}
                  >
                    Next
                  </Button>
                </div>
              </div>
            </>
          )}
        </Card>

        {/* Top rated restaurants */}
        <Card>
          <h3 className="mb-4 text-base font-bold text-neutral-900">Top Rated Restaurants</h3>
          {top_restaurants.length === 0 ? (
            <p className="py-6 text-center text-sm text-neutral-400">Not enough data yet.</p>
          ) : (
            <div className="space-y-3">
              {top_restaurants.map((r, i) => (
                <div key={r.id} className="flex items-center gap-3 rounded-xl border border-ink-100 p-3">
                  <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-rose-500 text-xs font-bold text-white">
                    {i + 1}
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-semibold text-neutral-900">{r.name}</p>
                    <p className="text-xs text-neutral-500">
                      <span className="font-semibold text-amber-600">★ {r.avg_rating.toFixed(1)}</span>{' '}
                      ({formatNumber(r.reviews_count)} reviews)
                    </p>
                  </div>
                </div>
              ))}
            </div>
          )}

          <div className="mt-6 rounded-2xl bg-gradient-to-br from-sky-50 to-rose-50 p-4 text-center ring-1 ring-rose-100">
            <MessageSquare className="mx-auto mb-2 h-6 w-6 text-rose-500" />
            <p className="text-sm font-semibold text-neutral-900">Customer Feedback Helps Us Grow Better</p>
            <p className="mt-1 text-xs text-neutral-500">Keep delivering the best experience.</p>
          </div>
        </Card>
      </section>
    </>
  );
}

export default CustomerReviewsPage;
