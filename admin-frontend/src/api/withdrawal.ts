import { adminApiRequest } from '@/lib/api';

export type WithdrawalStatus = 'pending_review' | 'pending_payment' | 'payment_failed' | 'paid' | 'rejected' | 'cancelled';

export interface WithdrawalMessage {
  id: number;
  user_id?: number | null;
  sender_type: 'user' | 'admin' | 'system';
  message: string;
  created_at: number;
}

export interface WithdrawalRecord {
  id: number;
  user_id: number;
  user?: { id: number; email: string; commission_balance: number } | null;
  amount: number;
  withdraw_method: string;
  withdraw_account: string;
  status: WithdrawalStatus;
  status_text: string;
  review_remark?: string | null;
  payment_remark?: string | null;
  review_operator?: { id: number; email: string } | null;
  reviewed_at?: number | null;
  payment_operator?: { id: number; email: string } | null;
  paid_at?: number | null;
  payment_reference?: string | null;
  created_at: number;
  updated_at: number;
  messages?: WithdrawalMessage[];
  timeline?: Array<{ id: number; type: string; status: WithdrawalStatus; title: string; description?: string | null; actor_type: string; actor_id?: number | null; created_at: number }>;
}

export async function fetchWithdrawals(params: { current: number; pageSize: number; status?: string; email?: string; userId?: number }) {
  const res = await adminApiRequest<WithdrawalRecord[]>('/withdrawal/fetch', {
    params: { current: params.current, pageSize: params.pageSize, status: params.status, email: params.email, user_id: params.userId },
  });
  return { data: res.data ?? [], total: res.total ?? 0 };
}

export async function fetchWithdrawalDetail(id: number) {
  const res = await adminApiRequest<WithdrawalRecord>('/withdrawal/detail', { params: { id } });
  return res.data;
}

export async function reviewWithdrawal(payload: { id: number; action: 'approve' | 'reject'; remark?: string }) {
  const res = await adminApiRequest<WithdrawalRecord>('/withdrawal/review', { method: 'POST', body: payload });
  return res.data;
}

export async function recordWithdrawalPayment(payload: { id: number; result: 'paid' | 'failed'; reference?: string; remark?: string }) {
  const res = await adminApiRequest<WithdrawalRecord>('/withdrawal/payment', { method: 'POST', body: payload });
  return res.data;
}

export async function replyToWithdrawal(id: number, message: string) {
  const res = await adminApiRequest<WithdrawalMessage>(`/withdrawal/${id}/reply`, { method: 'POST', body: { message } });
  return res.data;
}
