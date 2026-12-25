import type { AdminHref } from '@/router';
import {
  Activity,
  Bell,
  BookOpen,
  CreditCard,
  FileText,
  Gift,
  LayoutDashboard,
  MessageSquare,
  Network,
  Package,
  Palette,
  Plug,
  Route as RouteIcon,
  Server,
  Settings,
  Shield,
  Sliders,
  Ticket,
  Users,
  Wallet,
  type LucideIcon,
} from 'lucide-react';

export interface NavLeafItem {
  id: string;
  titleKey: string;
  href: AdminHref;
  icon: LucideIcon;
}

export interface NavGroupItem {
  id: string;
  titleKey: string;
  icon: LucideIcon;
  children: NavLeafItem[];
}

export type NavItem = NavLeafItem | NavGroupItem;

export function isNavGroup(item: NavItem): item is NavGroupItem {
  return 'children' in item;
}

export const ADMIN_NAVIGATION: NavItem[] = [
  {
    id: 'dashboard',
    titleKey: 'nav.dashboard',
    href: '/',
    icon: LayoutDashboard,
  },
  {
    id: 'system-management',
    titleKey: 'nav.systemManagement',
    icon: Settings,
    children: [
      {
        id: 'system-config',
        titleKey: 'nav.systemConfig',
        href: '/config/system',
        icon: Sliders,
      },
      {
        id: 'plugin-management',
        titleKey: 'nav.pluginManagement',
        href: '/config/plugin',
        icon: Plug,
      },
      {
        id: 'theme-config',
        titleKey: 'nav.themeConfig',
        href: '/config/theme',
        icon: Palette,
      },
      {
        id: 'notice-management',
        titleKey: 'nav.noticeManagement',
        href: '/config/notice',
        icon: Bell,
      },
      {
        id: 'payment-config',
        titleKey: 'nav.paymentConfig',
        href: '/config/payment',
        icon: CreditCard,
      },
      {
        id: 'knowledge-management',
        titleKey: 'nav.knowledgeManagement',
        href: '/config/knowledge',
        icon: BookOpen,
      },
    ],
  },
  {
    id: 'node-management',
    titleKey: 'nav.nodeManagement',
    icon: Network,
    children: [
      {
        id: 'machine-management',
        titleKey: 'nav.machineManagement',
        href: '/server/machine',
        icon: Server,
      },
      {
        id: 'node-manage',
        titleKey: 'nav.nodeManage',
        href: '/server/manage',
        icon: Network,
      },
      {
        id: 'permission-group-management',
        titleKey: 'nav.permissionGroupManagement',
        href: '/server/group',
        icon: Shield,
      },
      {
        id: 'route-management',
        titleKey: 'nav.routeManagement',
        href: '/server/route',
        icon: RouteIcon,
      },
    ],
  },
  {
    id: 'subscription-management',
    titleKey: 'nav.subscriptionManagement',
    icon: Package,
    children: [
      {
        id: 'plan-management',
        titleKey: 'nav.planManagement',
        href: '/finance/plan',
        icon: Package,
      },
      {
        id: 'order-management',
        titleKey: 'nav.orderManagement',
        href: '/finance/order',
        icon: FileText,
      },
      {
        id: 'coupon-management',
        titleKey: 'nav.couponManagement',
        href: '/finance/coupon',
        icon: Ticket,
      },
      {
        id: 'gift-card-management',
        titleKey: 'nav.giftCardManagement',
        href: '/finance/gift-card',
        icon: Gift,
      },
    ],
  },
  {
    id: 'user-management',
    titleKey: 'nav.userManagement',
    icon: Users,
    children: [
      {
        id: 'user-manage',
        titleKey: 'nav.userManage',
        href: '/user/manage',
        icon: Users,
      },
      {
        id: 'ticket-management',
        titleKey: 'nav.ticketManagement',
        href: '/user/ticket',
        icon: MessageSquare,
      },
      {
        id: 'withdrawal-management',
        titleKey: 'nav.withdrawalManagement',
        href: '/user/withdrawals',
        icon: Wallet,
      },
      {
        id: 'traffic-reset-logs',
        titleKey: 'nav.trafficResetLogs',
        href: '/user/traffic-reset-logs',
        icon: Activity,
      },
    ],
  },
];

export const FLAT_NAV_ITEMS: Array<NavLeafItem & { groupTitleKey?: string }> =
  ADMIN_NAVIGATION.flatMap((item) =>
    isNavGroup(item)
      ? item.children.map((child) => ({ ...child, groupTitleKey: item.titleKey }))
      : [item],
  );
