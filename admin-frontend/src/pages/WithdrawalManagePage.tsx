import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Check, CircleDollarSign, Loader2, Search, X } from 'lucide-react';
import { toast } from 'sonner';
import { fetchWithdrawalDetail, fetchWithdrawals, recordWithdrawalPayment, replyToWithdrawal, reviewWithdrawal, type WithdrawalRecord, type WithdrawalStatus } from '@/api/withdrawal';
import { DataTablePagination } from '@/components/shared/DataTablePagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';
import { formatCurrency } from '@/lib/format';

const statuses: Array<WithdrawalStatus | 'all'> = ['pending_review', 'pending_payment', 'payment_failed', 'paid', 'rejected', 'cancelled', 'all'];

function formatTime(value?: number | null) {
  if (!value) return '—';
  return new Date(value * 1000).toLocaleString();
}

export default function WithdrawalManagePage() {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const [status, setStatus] = useState<string>('pending_review');
  const [email, setEmail] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(20);
  const [activeId, setActiveId] = useState<number | null>(null);
  const [reviewAction, setReviewAction] = useState<'approve' | 'reject' | null>(null);
  const [reviewRemark, setReviewRemark] = useState('');
  const [paymentResult, setPaymentResult] = useState<'paid' | 'failed'>('paid');
  const [paymentReference, setPaymentReference] = useState('');
  const [paymentRemark, setPaymentRemark] = useState('');
  const [paymentOpen, setPaymentOpen] = useState(false);
  const [reply, setReply] = useState('');

  const listQuery = useQuery({
    queryKey: ['admin-withdrawals', page, pageSize, status, email],
    queryFn: () => fetchWithdrawals({
      current: page,
      pageSize,
      ...(status !== 'all' ? { status } : {}),
      ...(email ? (/^\d+$/.test(email) ? { userId: Number(email) } : { email }) : {}),
    }),
  });
  const detailQuery = useQuery({
    queryKey: ['admin-withdrawal-detail', activeId],
    queryFn: () => fetchWithdrawalDetail(activeId!),
    enabled: activeId !== null,
    refetchInterval: (query) => {
      const current = query.state.data?.status;
      return current === 'pending_review' || current === 'pending_payment' || current === 'payment_failed' ? 10000 : false;
    },
  });
  const detail = detailQuery.data;
  const invalidate = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: ['admin-withdrawals'] }),
      queryClient.invalidateQueries({ queryKey: ['admin-withdrawal-detail', activeId] }),
    ]);
  };
  const reviewMutation = useMutation({
    mutationFn: reviewWithdrawal,
    onSuccess: async () => { toast.success(reviewAction === 'approve' ? '审核已通过，申请进入待打款' : '申请已拒绝并退回佣金'); setReviewAction(null); setReviewRemark(''); await invalidate(); },
  });
  const paymentMutation = useMutation({
    mutationFn: recordWithdrawalPayment,
    onSuccess: async () => { toast.success(paymentResult === 'paid' ? '已登记打款完成' : '已登记打款失败'); setPaymentOpen(false); setPaymentRemark(''); setPaymentReference(''); await invalidate(); },
  });
  const replyMutation = useMutation({
    mutationFn: () => replyToWithdrawal(activeId!, reply.trim()),
    onSuccess: async () => { setReply(''); await invalidate(); },
  });
  const rows = listQuery.data?.data ?? [];
  const total = listQuery.data?.total ?? 0;

  const submitSearch = (e: React.FormEvent) => { e.preventDefault(); setPage(1); setEmail(search.trim()); };
  const statusLabel = useMemo(() => (record: WithdrawalRecord) => t(`withdrawal.statuses.${record.status}`, { defaultValue: record.status_text }), [t]);

  return (
    <div className="space-y-5">
      <div>
        <h1 className="text-2xl font-semibold">{t('withdrawal.title')}</h1>
        <p className="mt-1 text-sm text-muted-foreground">{t('withdrawal.subtitle')}</p>
      </div>
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <Select value={status} onValueChange={(value) => { setStatus(value); setPage(1); }}>
          <SelectTrigger className="w-full sm:w-48"><SelectValue /></SelectTrigger>
          <SelectContent>
            {statuses.map((item) => <SelectItem key={item} value={item}>{item === 'all' ? t('withdrawal.allStatuses') : t(`withdrawal.statuses.${item}`)}</SelectItem>)}
          </SelectContent>
        </Select>
        <form className="flex gap-2" onSubmit={submitSearch}>
          <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('withdrawal.searchEmail')} className="w-56" />
          <Button type="submit" variant="outline"><Search className="h-4 w-4" />{t('withdrawal.search')}</Button>
        </form>
      </div>
      <div className="overflow-hidden rounded-xl border bg-card">
        {listQuery.isLoading ? <div className="space-y-3 p-4"><Skeleton className="h-10 w-full" /><Skeleton className="h-10 w-full" /></div> : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-muted/40 text-left text-xs text-muted-foreground"><tr><th className="px-4 py-3">申请 / 用户</th><th className="px-4 py-3">金额</th><th className="px-4 py-3">收款方式</th><th className="px-4 py-3">状态</th><th className="px-4 py-3">更新时间</th><th className="px-4 py-3 text-right">操作</th></tr></thead>
              <tbody className="divide-y">
                {rows.map((row) => <tr key={row.id} className="hover:bg-muted/20">
                  <td className="px-4 py-3"><div className="font-medium">#{row.id}</div><div className="text-xs text-muted-foreground">{row.user?.email ?? `用户 #${row.user_id}`}</div></td>
                  <td className="px-4 py-3 font-mono">{formatCurrency(row.amount)}</td>
                  <td className="px-4 py-3"><div>{row.withdraw_method}</div><div className="max-w-48 truncate text-xs text-muted-foreground">{row.withdraw_account}</div></td>
                  <td className="px-4 py-3"><Badge variant={row.status === 'paid' ? 'default' : row.status === 'rejected' || row.status === 'payment_failed' ? 'destructive' : 'outline'}>{statusLabel(row)}</Badge></td>
                  <td className="px-4 py-3 text-xs text-muted-foreground">{formatTime(row.updated_at)}</td>
                  <td className="px-4 py-3 text-right"><Button variant="outline" size="sm" onClick={() => setActiveId(row.id)}>处理申请</Button></td>
                </tr>)}
                {rows.length === 0 && <tr><td colSpan={6} className="px-4 py-12 text-center text-muted-foreground">{t('withdrawal.empty')}</td></tr>}
              </tbody>
            </table>
          </div>
        )}
        <div className="border-t p-3"><DataTablePagination page={page} pageSize={pageSize} pageSizeOptions={[10, 20, 50, 100]} total={total} onPageChange={setPage} onPageSizeChange={setPageSize} /></div>
      </div>

      <Dialog open={activeId !== null} onOpenChange={(open) => { if (!open) setActiveId(null); }}>
        <DialogContent className="max-h-[92vh] max-w-3xl overflow-y-auto">
          <DialogHeader><DialogTitle>{t('withdrawal.detailTitle', { id: activeId })}</DialogTitle></DialogHeader>
          {detailQuery.isLoading || !detail ? <Skeleton className="h-40 w-full" /> : <div className="space-y-5">
            <div className="grid gap-3 rounded-lg border p-4 sm:grid-cols-2">
              <div><div className="text-xs text-muted-foreground">用户</div><div>{detail.user?.email}（#{detail.user_id}）</div></div>
              <div><div className="text-xs text-muted-foreground">当前状态</div><Badge>{detail.status_text}</Badge></div>
              <div><div className="text-xs text-muted-foreground">申请金额</div><div className="font-mono">{formatCurrency(detail.amount)}</div></div>
              <div><div className="text-xs text-muted-foreground">收款方式 / 账号</div><div>{detail.withdraw_method} · {detail.withdraw_account}</div></div>
              <div><div className="text-xs text-muted-foreground">提交时间</div><div>{formatTime(detail.created_at)}</div></div>
              <div><div className="text-xs text-muted-foreground">用户当前佣金余额</div><div>{formatCurrency(detail.user?.commission_balance ?? 0)}</div></div>
            </div>
            <div className="flex flex-wrap gap-2">
              {detail.status === 'pending_review' && <>
                <Button onClick={() => { setReviewAction('approve'); setReviewRemark(''); }}><Check className="h-4 w-4" />审核通过</Button>
                <Button variant="destructive" onClick={() => { setReviewAction('reject'); setReviewRemark(''); }}><X className="h-4 w-4" />拒绝申请</Button>
              </>}
              {(detail.status === 'pending_payment' || detail.status === 'payment_failed') && <Button onClick={() => { setPaymentResult('paid'); setPaymentOpen(true); }}><CircleDollarSign className="h-4 w-4" />登记打款结果</Button>}
            </div>
            <section className="space-y-3"><h3 className="text-sm font-semibold">处理时间线</h3>{detail.timeline?.map((event) => <div key={event.id} className="border-l-2 border-primary/30 pl-4"><div className="flex justify-between gap-2 text-sm font-medium"><span>{event.title}</span><span className="text-xs font-normal text-muted-foreground">{formatTime(event.created_at)}</span></div>{event.description && <p className="mt-1 whitespace-pre-wrap text-sm text-muted-foreground">{event.description}</p>}</div>)}</section>
            <section className="space-y-3 border-t pt-4"><h3 className="text-sm font-semibold">沟通记录</h3>{detail.messages?.map((message) => <div key={message.id} className="rounded-md bg-muted/40 p-3 text-sm"><div className="mb-1 text-xs text-muted-foreground">{message.sender_type} · {formatTime(message.created_at)}</div><p className="whitespace-pre-wrap">{message.message}</p></div>)}{detail.status !== 'paid' && detail.status !== 'rejected' && detail.status !== 'cancelled' && <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); if (reply.trim()) replyMutation.mutate(); }}><Input value={reply} onChange={(e) => setReply(e.target.value)} placeholder="回复用户" /><Button type="submit" disabled={!reply.trim() || replyMutation.isPending}>发送</Button></form>}</section>
          </div>}
        </DialogContent>
      </Dialog>

      <Dialog open={reviewAction !== null} onOpenChange={(open) => { if (!open) setReviewAction(null); }}>
        <DialogContent className="max-w-md"><DialogHeader><DialogTitle>{reviewAction === 'approve' ? '审核通过' : '拒绝提现申请'}</DialogTitle></DialogHeader><div className="space-y-2"><Label>{reviewAction === 'reject' ? '拒绝原因（必填）' : '审核备注（可选）'}</Label><Textarea value={reviewRemark} onChange={(e) => setReviewRemark(e.target.value)} /></div><Button disabled={reviewMutation.isPending || (reviewAction === 'reject' && !reviewRemark.trim())} onClick={() => activeId && reviewAction && reviewMutation.mutate({ id: activeId, action: reviewAction, remark: reviewRemark.trim() || undefined })}>{reviewMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}确认</Button></DialogContent>
      </Dialog>

      <Dialog open={paymentOpen} onOpenChange={setPaymentOpen}>
        <DialogContent className="max-w-md"><DialogHeader><DialogTitle>登记打款结果</DialogTitle></DialogHeader><div className="space-y-3"><Select value={paymentResult} onValueChange={(v) => setPaymentResult(v as 'paid' | 'failed')}><SelectTrigger><SelectValue /></SelectTrigger><SelectContent><SelectItem value="paid">打款成功</SelectItem><SelectItem value="failed">打款失败</SelectItem></SelectContent></Select><div className="space-y-1"><Label>外部流水号（可选）</Label><Input value={paymentReference} onChange={(e) => setPaymentReference(e.target.value)} /></div><div className="space-y-1"><Label>{paymentResult === 'failed' ? '失败原因（必填）' : '备注（可选）'}</Label><Textarea value={paymentRemark} onChange={(e) => setPaymentRemark(e.target.value)} /></div></div><Button disabled={paymentMutation.isPending || (paymentResult === 'failed' && !paymentRemark.trim())} onClick={() => activeId && paymentMutation.mutate({ id: activeId, result: paymentResult, reference: paymentReference.trim() || undefined, remark: paymentRemark.trim() || undefined })}>{paymentMutation.isPending && <Loader2 className="h-4 w-4 animate-spin" />}提交结果</Button></DialogContent>
      </Dialog>
    </div>
  );
}
