import { apiRequest } from '@/lib/api';

export type WithdrawalStatus =
  | 'pending_review'
  | 'pending_payment'
  | 'payment_failed'
  | 'paid'
  | 'rejected'
  | 'cancelled';

export interface WithdrawalTimelineEvent {
  id: number;
  type: string;
  status: WithdrawalStatus;
  title: string;
  description?: string | null;
  actor_type: 'user' | 'admin' | 'system';
  created_at: number;
}

export interface WithdrawalMessage {
  id: number;
  sender_type: 'user' | 'admin' | 'system';
  sender_name: string;
  message: string;
  created_at: number;
}

export interface WithdrawalItem {
  id: number;
  status: WithdrawalStatus;
  status_text: string;
  amount: number;
  withdraw_method: string;
  withdraw_account?: string;
  withdraw_account_masked?: string;
  created_at: number;
  updated_at: number;
  last_event_at?: number;
  last_event_text?: string;
  available_commission?: number;
  review?: { result: string; operator_name?: string | null; processed_at?: number | null; remark?: string | null };
  payment?: { result: string | null; operator_name?: string | null; processed_at?: number | null; reference?: string | null; remark?: string | null };
  actions?: { can_cancel: boolean; can_reply: boolean };
  timeline?: WithdrawalTimelineEvent[];
  messages?: WithdrawalMessage[];
}

export async function fetchWithdrawals(current = 1, pageSize = 10) {
  const res = await apiRequest<WithdrawalItem[]>('/user/withdrawal/fetch', {
    params: { current, page_size: pageSize },
  });
  return { data: res.data ?? [], total: res.total ?? 0 };
}

export async function fetchWithdrawalDetail(id: number): Promise<WithdrawalItem> {
  const res = await apiRequest<WithdrawalItem>('/user/withdrawal/detail', { params: { id } });
  return res.data;
}

export async function createWithdrawal(payload: {
  amount: number;
  withdraw_method: string;
  withdraw_account: string;
  idempotency_key: string;
}): Promise<WithdrawalItem> {
  const res = await apiRequest<WithdrawalItem>('/user/withdrawal/create', {
    method: 'POST',
    body: payload,
  });
  return res.data;
}

export async function cancelWithdrawal(id: number): Promise<WithdrawalItem> {
  const res = await apiRequest<WithdrawalItem>('/user/withdrawal/cancel', {
    method: 'POST',
    body: { id },
  });
  return res.data;
}

export async function replyWithdrawal(payload: { id: number; message: string }): Promise<WithdrawalMessage> {
  const res = await apiRequest<WithdrawalMessage>('/user/withdrawal/reply', {
    method: 'POST',
    body: payload,
  });
  return res.data;
}
