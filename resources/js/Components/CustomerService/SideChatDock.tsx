import React, { useState, useMemo, useEffect, useRef } from 'react';
import { Link } from '@inertiajs/react';

export interface SideChatMessage {
  id: string;
  sender: 'buyer' | 'seller';
  message_type?: string;
  is_auto?: boolean;
  is_system?: boolean;
  text: string;
  timestamp: string;
  status?: string;
}

export interface SideChatOrder {
  order_sn: string;
  product_name: string;
  variation: string;
  sku: string;
  price: number;
  status: string;
  image_url?: string | null;
}

export interface SideChatConversation {
  id: string;
  channel: 'shopee' | 'tiktok';
  channel_label: string;
  shop_name: string;
  buyer_username: string;
  buyer_name: string;
  unread_count: number;
  last_message: string;
  last_message_time: string;
  is_today?: boolean;
  group: 'unread' | 'auto' | 'manual';
  order: SideChatOrder;
  messages: SideChatMessage[];
}

export interface SideChatProps {
  isOpen?: boolean;
  onClose?: () => void;
}

const QUICK_REPLIES = [
  { label: 'Stok Ready', text: 'Halo kak! Variasi dan ukuran ini ready stok siap kirim ya.' },
  { label: 'Size Chart', text: 'Size Chart: 36 (22.5cm), 37 (23cm), 38 (24cm), 39 (24.5cm), 40 (25.5cm).' },
  { label: 'Info Kirim', text: 'Pesanan yang masuk sebelum jam 15:00 WIB diproses kirim hari ini ya kak.' },
  { label: 'Tukar Size', text: 'Bisa tukar ukuran jika kebesaran/kekecilan kak, syarat label dan dus masih lengkap.' },
];

export default function SideChatDock({ isOpen: controlledIsOpen, onClose }: SideChatProps = {}) {
  const [internalIsOpen, setInternalIsOpen] = useState(false);
  const isOpen = controlledIsOpen !== undefined ? controlledIsOpen : internalIsOpen;

  const handleClose = () => {
    if (onClose) {
      onClose();
    } else {
      setInternalIsOpen(false);
    }
  };

  const [conversations, setConversations] = useState<SideChatConversation[]>([]);
  const [selectedConvId, setSelectedConvId] = useState<string | null>(null);
  const [channelFilter, setChannelFilter] = useState<'all' | 'shopee' | 'tiktok'>('all');
  const [tab, setTab] = useState<'today' | 'all'>('all');
  const [searchQuery, setSearchQuery] = useState('');
  const [replyText, setReplyText] = useState('');
  const [showOrderCard, setShowOrderCard] = useState(true);
  const [activeMsgMenuId, setActiveMsgMenuId] = useState<string | null>(null);
  const [quotedMsg, setQuotedMsg] = useState<SideChatMessage | null>(null);
  const [showQuickMenu, setShowQuickMenu] = useState(false);

  // Accordion toggle states
  const [openUnread, setOpenUnread] = useState(true);
  const [openAuto, setOpenAuto] = useState(true);
  const [openManual, setOpenManual] = useState(true);

  const messagesEndRef = useRef<HTMLDivElement>(null);
  const replyInputRef = useRef<HTMLInputElement>(null);

  const shopeeCount = useMemo(
    () => conversations.filter((c) => c.channel === 'shopee').length,
    [conversations]
  );

  const tiktokCount = useMemo(
    () => conversations.filter((c) => c.channel === 'tiktok').length,
    [conversations]
  );

  // Listen to custom event from topbar header / right rail button
  useEffect(() => {
    const handleToggle = () => {
      if (onClose && controlledIsOpen !== undefined) {
        if (controlledIsOpen) onClose();
      } else {
        setInternalIsOpen((prev) => !prev);
      }
    };
    window.addEventListener('toggle-side-chat-dock', handleToggle);
    return () => window.removeEventListener('toggle-side-chat-dock', handleToggle);
  }, [controlledIsOpen, onClose]);

  const mapApiConversations = (rawList: any[]): SideChatConversation[] => {
    return rawList.map((c: any) => ({
      id: String(c.id),
      channel: c.channel === 'tiktok' ? 'tiktok' : 'shopee',
      channel_label: c.channel_label || (c.channel === 'shopee' ? 'Shopee' : 'TikTok Shop'),
      shop_name: c.shop_name || (c.channel === 'shopee' ? 'Record Shoes Official Shop' : 'Record Shoes Official TikTok'),
      buyer_username: c.buyer_username || 'buyer',
      buyer_name: c.buyer_name || c.buyer_username || 'Pembeli',
      unread_count: Number(c.unread_count || 0),
      last_message: c.last_message || '',
      last_message_time: c.last_message_time || '',
      is_today: Boolean(c.is_today),
      group: (c.unread_count > 0
        ? 'unread'
        : c.group === 'auto'
          ? 'auto'
          : 'manual') as 'unread' | 'auto' | 'manual',
      order: c.order || {
        order_sn: '-',
        product_name: '-',
        variation: '-',
        sku: '-',
        price: 0,
        status: '-',
        image_url: null,
      },
      messages: Array.isArray(c.messages)
        ? c.messages.map((m: any) => ({
            id: String(m.id),
            sender: m.sender === 'buyer' ? 'buyer' : 'seller',
            message_type: m.message_type || 'text',
            is_auto: Boolean(m.is_auto || m.message_type === 'shopee_ai'),
            is_system: Boolean(m.is_system || m.message_type === 'system'),
            text: m.text || '',
            timestamp: m.timestamp || '',
            status: m.status || 'read',
          }))
        : [],
    }));
  };

  useEffect(() => {
    const handleSyncFromPage = (e: any) => {
      if (Array.isArray(e.detail)) {
        setConversations(mapApiConversations(e.detail));
      }
    };
    window.addEventListener('cs-conversations-updated', handleSyncFromPage as any);
    return () => window.removeEventListener('cs-conversations-updated', handleSyncFromPage as any);
  }, []);

  useEffect(() => {
    const handleActiveChanged = (e: any) => {
      if (e.detail !== undefined) {
        setSelectedConvId(e.detail ? String(e.detail) : null);
      }
    };
    window.addEventListener('cs-active-conversation-changed', handleActiveChanged as any);
    return () => window.removeEventListener('cs-active-conversation-changed', handleActiveChanged as any);
  }, []);

  const isOpenRef = useRef(isOpen);
  useEffect(() => {
    isOpenRef.current = isOpen;
  }, [isOpen]);

  useEffect(() => {
    let isMounted = true;
    let tick = 0;
    const fetchLive = () => {
      if (document.hidden) return;
      fetch('/customer-service/poll', {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      })
        .then((res) => (res.ok ? res.json() : null))
        .then((data) => {
          if (!isMounted) return;
          if (data?.conversations && Array.isArray(data.conversations)) {
            const mapped = mapApiConversations(data.conversations);
            setConversations(mapped);
            const unreadCount = mapped.reduce((acc, c) => acc + (c.unread_count > 0 ? 1 : 0), 0);
            window.dispatchEvent(new CustomEvent('cs-unread-count-updated', { detail: unreadCount }));
          }
        })
        .catch(() => {});
    };

    fetchLive();
    // Laci chat terbuka: 10 detik. Tertutup: 30 detik (cukup untuk badge unread). Tab disembunyikan: berhenti.
    const interval = setInterval(() => {
      tick += 1;
      if (isOpenRef.current || tick % 3 === 0) fetchLive();
    }, 10000);
    const onVisible = () => {
      if (!document.hidden) fetchLive();
    };
    document.addEventListener('visibilitychange', onVisible);
    return () => {
      isMounted = false;
      clearInterval(interval);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, []);

  const activeConv = useMemo(() => {
    if (!selectedConvId) return null;
    return conversations.find((c) => c.id === selectedConvId) || null;
  }, [conversations, selectedConvId]);

  useEffect(() => {
    if (activeConv) {
      messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
      setShowOrderCard(true);
      setActiveMsgMenuId(null);
      setQuotedMsg(null);
    }
  }, [activeConv?.id, activeConv?.messages.length]);

  const filteredList = useMemo(() => {
    return conversations.filter((c) => {
      if (channelFilter !== 'all' && c.channel !== channelFilter) return false;
      if (tab === 'today' && !c.is_today) return false;
      if (searchQuery.trim() !== '') {
        const q = searchQuery.toLowerCase();
        const matchName = (c.buyer_name || '').toLowerCase().includes(q);
        const matchUser = (c.buyer_username || '').toLowerCase().includes(q);
        const matchSn = c.order?.order_sn ? c.order.order_sn.toLowerCase().includes(q) : false;
        const matchMsg = (c.last_message || '').toLowerCase().includes(q);
        if (!matchName && !matchUser && !matchSn && !matchMsg) return false;
      }
      return true;
    });
  }, [conversations, channelFilter, tab, searchQuery]);

  const unreadItems = useMemo(
    () => filteredList.filter((c) => c.group === 'unread' || c.unread_count > 0),
    [filteredList]
  );
  const autoItems = useMemo(
    () => filteredList.filter((c) => c.group === 'auto' && c.unread_count === 0),
    [filteredList]
  );
  const manualItems = useMemo(
    () => filteredList.filter((c) => c.group === 'manual' && c.unread_count === 0),
    [filteredList]
  );

  const handleSendReply = async (e?: React.FormEvent) => {
    if (e) e.preventDefault();
    if (!replyText.trim() || !activeConv) return;

    const rawText = replyText.trim();
    const textToSend = quotedMsg ? `> "${quotedMsg.text}"\n${rawText}` : rawText;
    const tempId = `sc-msg-${Date.now()}`;
    const newMsg: SideChatMessage = {
      id: tempId,
      sender: 'seller',
      message_type: 'text',
      text: textToSend,
      timestamp: new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }),
      status: 'sent',
    };

    setConversations((prev) =>
      prev.map((c) =>
        c.id === activeConv.id
          ? {
              ...c,
              unread_count: 0,
              group: 'manual',
              last_message: rawText,
              last_message_time: 'Baru saja',
              is_today: true,
              messages: [...c.messages, newMsg],
            }
          : c
      )
    );

    setReplyText('');
    setQuotedMsg(null);
    setShowQuickMenu(false);

    try {
      const csrfToken = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content;
      await fetch('/customer-service/send-message', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
        body: JSON.stringify({
          conversation_id: activeConv.id,
          text: textToSend,
        }),
      });
      window.dispatchEvent(new CustomEvent('cs-message-sent', { detail: activeConv.id }));
    } catch {}
  };

  const handleSelectConv = (convId: string) => {
    setSelectedConvId(convId);
    window.dispatchEvent(new CustomEvent('cs-select-conversation', { detail: convId }));

    setConversations((prev) =>
      prev.map((c) => (c.id === convId ? { ...c, unread_count: 0 } : c))
    );

    try {
      const csrfToken = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content;
      fetch(`/customer-service/${convId}/read`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
        },
      }).catch(() => {});
    } catch {}
  };

  const renderConversationRow = (c: SideChatConversation) => {
    const isActive = c.id === selectedConvId;
    return (
      <div
        key={c.id}
        onClick={() => handleSelectConv(c.id)}
        className={`flex cursor-pointer items-start gap-2.5 px-3 py-2.5 transition-colors ${
          isActive
            ? 'bg-orange-50/70'
            : c.unread_count > 0
              ? 'bg-orange-50/20 hover:bg-slate-50'
              : 'hover:bg-slate-50'
        }`}
      >
        <div className="relative shrink-0">
          <div className="flex h-9 w-9 items-center justify-center rounded-full bg-slate-200 text-xs font-bold text-slate-700">
            {c.buyer_name.charAt(0).toUpperCase()}
          </div>
          <span
            className={`absolute -bottom-0.5 -right-0.5 flex h-3.5 w-3.5 items-center justify-center rounded-full text-[8px] font-bold text-white shadow-2xs ${
              c.channel === 'shopee' ? 'bg-[#EE4D2D]' : 'bg-black'
            }`}
          >
            {c.channel === 'shopee' ? 'S' : 'T'}
          </span>
        </div>

        <div className="min-w-0 flex-1">
          <div className="flex items-center justify-between gap-2">
            <span className={`truncate text-xs ${c.unread_count > 0 ? 'font-bold text-slate-900' : 'font-semibold text-slate-800'}`}>
              {c.buyer_username}
            </span>
            <span className="shrink-0 text-[10px] text-slate-400 tabular-nums">
              {c.last_message_time}
            </span>
          </div>
          <p className={`mt-0.5 truncate text-[11px] leading-tight ${c.unread_count > 0 ? 'font-medium text-slate-800' : 'text-slate-500'}`}>
            {c.last_message || 'Klik untuk lihat pesan'}
          </p>
        </div>

        {c.unread_count > 0 && (
          <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-[#EE4D2D]" />
        )}
      </div>
    );
  };

  const renderAccordionSection = (
    title: string,
    items: SideChatConversation[],
    isOpenSection: boolean,
    toggleSection: () => void,
    emptyText: string,
    hasUnreadDot = false
  ) => (
    <div>
      <button
        type="button"
        onClick={toggleSection}
        className="flex w-full cursor-pointer items-center justify-between px-3 py-2 text-left text-xs font-bold text-slate-700 transition-colors hover:bg-slate-50"
      >
        <div className="flex items-center gap-1.5">
          <span className="text-[10px] text-slate-500">{isOpenSection ? '▼' : '▶'}</span>
          <span>
            {title} ({items.length})
          </span>
        </div>
        {hasUnreadDot && items.length > 0 && <span className="h-2 w-2 rounded-full bg-rose-500" />}
      </button>

      {isOpenSection && (
        <div className="divide-y divide-slate-50">
          {items.length === 0 ? (
            <p className="px-5 py-3 text-[11px] text-slate-400">{emptyText}</p>
          ) : (
            items.map(renderConversationRow)
          )}
        </div>
      )}
    </div>
  );

  const hasValidOrder = Boolean(activeConv?.order?.order_sn && activeConv.order.order_sn !== '-');

  return (
    <>
      {isOpen && (
        <>
          <div
            onClick={handleClose}
            className="fixed inset-0 z-40 bg-slate-950/20 backdrop-blur-2xs md:hidden"
          />

          {/* =============================================================== */}
          {/* FLOATING CHAT WINDOW (Popped out to the LEFT on desktop)         */}
          {/* =============================================================== */}
          {activeConv && (
            <div
              className="fixed inset-y-0 right-0 z-50 flex w-full flex-col border border-slate-200 bg-white shadow-xl md:inset-y-auto md:bottom-4 md:right-[404px] md:h-[540px] md:w-[390px] md:rounded-xl overflow-hidden"
              style={{ animation: 'slideInRight 0.18s cubic-bezier(0.16, 1, 0.3, 1)' }}
            >
              {/* Popout Header */}
              <div className="flex h-12 shrink-0 items-center justify-between border-b border-slate-200 bg-white px-3.5">
                <div className="flex min-w-0 items-center gap-2.5">
                  <button
                    type="button"
                    onClick={() => setSelectedConvId(null)}
                    className="rounded p-1 text-slate-500 hover:bg-slate-100 md:hidden cursor-pointer"
                    title="Kembali ke daftar chat"
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2.2} stroke="currentColor" className="h-4 w-4">
                      <path strokeLinecap="round" strokeLinejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
                    </svg>
                  </button>
                  <div className="relative shrink-0">
                    <div className="flex h-8 w-8 items-center justify-center rounded-full bg-slate-200 text-xs font-bold text-slate-700">
                      {activeConv.buyer_name.charAt(0).toUpperCase()}
                    </div>
                    <span
                      className={`absolute -bottom-0.5 -right-0.5 flex h-3.5 w-3.5 items-center justify-center rounded-full text-[8px] font-bold text-white ${
                        activeConv.channel === 'shopee' ? 'bg-[#EE4D2D]' : 'bg-black'
                      }`}
                    >
                      {activeConv.channel === 'shopee' ? 'S' : 'T'}
                    </span>
                  </div>
                  <div className="min-w-0">
                    <div className="flex items-center gap-1">
                      <span className="truncate text-xs font-bold text-slate-900">
                        {activeConv.buyer_username}
                      </span>
                      <span
                        className={`rounded px-1.5 py-0.5 text-[9px] font-bold ${
                          activeConv.channel === 'shopee'
                            ? 'bg-orange-50 text-[#EE4D2D]'
                            : 'bg-slate-100 text-slate-800'
                        }`}
                      >
                        {activeConv.channel === 'shopee' ? 'Shopee' : 'TikTok'}
                      </span>
                    </div>
                    <p className="truncate text-[10px] text-slate-400">{activeConv.shop_name}</p>
                  </div>
                </div>

                <button
                  type="button"
                  onClick={() => setSelectedConvId(null)}
                  className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700 transition-colors cursor-pointer"
                  title="Tutup jendela chat"
                >
                  <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2} stroke="currentColor" className="h-4 w-4">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                  </svg>
                </button>
              </div>

              {/* Collapsible Order Inquiry Banner */}
              <div className="border-b border-slate-200 bg-white px-3.5 py-2">
                <div className="flex items-center justify-between text-[11px]">
                  <span className="font-medium text-slate-600">
                    {hasValidOrder ? 'Pembeli sedang menanyakan pesanan ini' : 'Info Pesanan Pembeli'}
                  </span>
                  <button
                    type="button"
                    onClick={() => setShowOrderCard((v) => !v)}
                    className="inline-flex cursor-pointer items-center gap-0.5 text-[11px] font-semibold text-slate-500 hover:text-slate-800"
                  >
                    <span>{showOrderCard ? 'Tutup' : 'Buka'}</span>
                    <svg
                      xmlns="http://www.w3.org/2000/svg"
                      fill="none"
                      viewBox="0 0 24 24"
                      strokeWidth={2}
                      stroke="currentColor"
                      className={`h-3 w-3 transition-transform ${showOrderCard ? '' : 'rotate-180'}`}
                    >
                      <path strokeLinecap="round" strokeLinejoin="round" d="M4.5 15.75l7.5-7.5 7.5 7.5" />
                    </svg>
                  </button>
                </div>

                {showOrderCard && (
                  <div className="mt-2 flex items-center gap-2.5 rounded-lg border border-slate-200 bg-slate-50/70 p-2">
                    {activeConv.order.image_url ? (
                      <img
                        src={activeConv.order.image_url}
                        alt={activeConv.order.product_name}
                        className="h-11 w-11 shrink-0 rounded-md border border-slate-200 object-cover bg-white"
                      />
                    ) : (
                      <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-400">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.6} stroke="currentColor" className="h-5 w-5">
                          <path strokeLinecap="round" strokeLinejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007z" />
                        </svg>
                      </div>
                    )}

                    <div className="min-w-0 flex-1 text-[11px]">
                      <div className="flex items-center gap-1.5">
                        <span className="font-bold text-[#EE4D2D]">{activeConv.order.status || 'Inquiry'}</span>
                        {hasValidOrder && (
                          <a
                            href={
                              activeConv.channel === 'shopee'
                                ? `/shopee-orders?search=${encodeURIComponent(activeConv.order.order_sn)}`
                                : `/tiktok-orders?search=${encodeURIComponent(activeConv.order.order_sn)}`
                            }
                            target="_blank"
                            rel="noopener noreferrer"
                            className="truncate font-mono text-[10px] text-slate-500 hover:text-sky-700 hover:underline"
                          >
                            #{activeConv.order.order_sn}
                          </a>
                        )}
                      </div>
                      <p className="mt-0.5 truncate font-semibold text-slate-800">
                        {activeConv.order.product_name}
                      </p>
                      <p className="text-[10px] text-slate-500">
                        {activeConv.order.variation && activeConv.order.variation !== '-' ? `${activeConv.order.variation} · ` : ''}
                        Total Pesanan:{' '}
                        <span className="font-bold text-slate-800">
                          Rp {Number(activeConv.order.price || 0).toLocaleString('id-ID')}
                        </span>
                      </p>
                    </div>
                  </div>
                )}
              </div>

              {/* Message Thread */}
              <div className="flex-1 space-y-2.5 overflow-y-auto bg-[#F7F8FA] p-3">
                {activeConv.messages.length === 0 ? (
                  <div className="flex h-full items-center justify-center text-center text-xs text-slate-400">
                    Belum ada riwayat pesan tersinkron.
                  </div>
                ) : (
                  activeConv.messages.map((m) => {
                    const isSystem = Boolean(m.is_system || m.message_type === 'system');
                    const isAutoAi = Boolean(m.is_auto || m.message_type === 'shopee_ai');
                    const isBuyer = m.sender === 'buyer';

                    if (isSystem) {
                      return (
                        <div key={m.id} className="flex justify-center py-1">
                          <div className="max-w-[90%] rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-center text-[11px] text-slate-500">
                            {m.text}
                          </div>
                        </div>
                      );
                    }

                    return (
                      <div
                        key={m.id}
                        className={`group flex flex-col ${isBuyer ? 'items-start' : 'items-end'}`}
                      >
                        <div className={`flex max-w-[88%] items-center gap-1.5 ${isBuyer ? 'flex-row' : 'flex-row-reverse'}`}>
                          <div
                            className={`rounded-xl px-3 py-2 text-xs leading-snug shadow-2xs ${
                              isBuyer
                                ? 'rounded-tl-xs border border-slate-200 bg-white text-slate-800'
                                : isAutoAi
                                  ? 'rounded-tr-xs border border-orange-200 bg-orange-50/90 text-slate-900'
                                  : 'rounded-tr-xs border border-emerald-200 bg-emerald-50 text-slate-900'
                            }`}
                          >
                            <p className="whitespace-pre-wrap break-words">{m.text}</p>
                            <div className="mt-1 flex items-center justify-end gap-1 text-[10px] text-slate-400">
                              <span>{m.timestamp}</span>
                              {!isBuyer && (
                                <span className="font-bold text-emerald-600">
                                  {m.status === 'failed' ? '⚠️' : '✓✓'}
                                </span>
                              )}
                            </div>
                          </div>

                          {/* Hover ... Menu */}
                          <div className="relative">
                            <button
                              type="button"
                              onClick={() => setActiveMsgMenuId(activeMsgMenuId === m.id ? null : m.id)}
                              className="rounded-md bg-white/90 p-1 text-slate-400 opacity-0 shadow-2xs ring-1 ring-slate-200 transition-opacity hover:text-slate-700 group-hover:opacity-100 cursor-pointer"
                              title="Opsi pesan"
                            >
                              <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="h-3.5 w-3.5">
                                <path d="M3 10a1.5 1.5 0 113 0 1.5 1.5 0 01-3 0zM8.5 10a1.5 1.5 0 113 0 1.5 1.5 0 01-3 0zM15.5 8.5a1.5 1.5 0 100 3 1.5 1.5 0 000-3z" />
                              </svg>
                            </button>

                            {activeMsgMenuId === m.id && (
                              <div className={`absolute top-6 z-20 w-24 rounded-lg border border-slate-200 bg-white py-1 shadow-lg ${isBuyer ? 'left-0' : 'right-0'}`}>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setQuotedMsg(m);
                                    setActiveMsgMenuId(null);
                                    replyInputRef.current?.focus();
                                  }}
                                  className="flex w-full items-center gap-1.5 px-2.5 py-1.5 text-left text-[11px] font-medium text-slate-700 hover:bg-slate-50 cursor-pointer"
                                >
                                  <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.8} stroke="currentColor" className="h-3.5 w-3.5 text-slate-500">
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M9 15L3 9m0 0l6-6M3 9h12a6 6 0 010 12h-3" />
                                  </svg>
                                  <span>Balas</span>
                                </button>
                              </div>
                            )}
                          </div>
                        </div>

                        {isAutoAi && (
                          <span className="mt-1 text-[10px] font-medium text-slate-500">
                            Dikirim oleh Asisten AI / Otomatis Shopee
                          </span>
                        )}
                      </div>
                    );
                  })
                )}
                <div ref={messagesEndRef} />
              </div>

              {/* Quote Reply Preview */}
              {quotedMsg && (
                <div className="flex items-center justify-between border-t border-slate-200 bg-slate-50 px-3 py-1.5 text-[11px]">
                  <div className="min-w-0 flex-1 border-l-2 border-[#EE4D2D] pl-2">
                    <p className="font-semibold text-slate-700">Membalas pesan:</p>
                    <p className="truncate text-slate-500">{quotedMsg.text}</p>
                  </div>
                  <button
                    type="button"
                    onClick={() => setQuotedMsg(null)}
                    className="ml-2 text-slate-400 hover:text-slate-700 cursor-pointer"
                  >
                    ✕
                  </button>
                </div>
              )}

              {/* Quick Replies Popover */}
              {showQuickMenu && (
                <div className="border-t border-slate-200 bg-white px-3 py-2 space-y-1 max-h-36 overflow-y-auto">
                  {QUICK_REPLIES.map((qr) => (
                    <button
                      key={qr.label}
                      type="button"
                      onClick={() => {
                        setReplyText(qr.text);
                        setShowQuickMenu(false);
                        replyInputRef.current?.focus();
                      }}
                      className="block w-full rounded-md px-2 py-1 text-left text-[11px] text-slate-700 hover:bg-slate-100 cursor-pointer"
                    >
                      <span className="font-bold text-slate-900">{qr.label}: </span>
                      <span className="text-slate-500">{qr.text}</span>
                    </button>
                  ))}
                </div>
              )}

              {/* Bottom Composer */}
              <form onSubmit={handleSendReply} className="border-t border-slate-200 bg-white px-3 py-2">
                <input
                  ref={replyInputRef}
                  type="text"
                  value={replyText}
                  onChange={(e) => setReplyText(e.target.value)}
                  placeholder="Tulis balasan ke pembeli..."
                  className="w-full border-0 bg-transparent px-0.5 py-1 text-xs text-slate-900 placeholder-slate-400 focus:outline-hidden focus:ring-0"
                />

                <div className="mt-1 flex items-center justify-between">
                  <div className="flex items-center gap-2 text-slate-500">
                    <button
                      type="button"
                      onClick={() => setShowQuickMenu((v) => !v)}
                      title="Template Balasan Cepat"
                      className={`rounded p-1 hover:bg-slate-100 hover:text-slate-800 cursor-pointer ${showQuickMenu ? 'bg-slate-100 text-[#EE4D2D]' : ''}`}
                    >
                      <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.8} stroke="currentColor" className="h-4 w-4">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 01.865-.501 48.172 48.172 0 003.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0012 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018z" />
                      </svg>
                    </button>
                    {hasValidOrder && (
                      <a
                        href={
                          activeConv.channel === 'shopee'
                            ? `/shopee-orders?search=${encodeURIComponent(activeConv.order.order_sn)}`
                            : `/tiktok-orders?search=${encodeURIComponent(activeConv.order.order_sn)}`
                        }
                        target="_blank"
                        rel="noopener noreferrer"
                        title="Lihat Order di ERP"
                        className="rounded p-1 hover:bg-slate-100 hover:text-slate-800"
                      >
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.8} stroke="currentColor" className="h-4 w-4">
                          <path strokeLinecap="round" strokeLinejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007z" />
                        </svg>
                      </a>
                    )}
                    <Link
                      href="/customer-service"
                      onClick={handleClose}
                      title="Buka di Webchat Penuh"
                      className="rounded p-1 hover:bg-slate-100 hover:text-slate-800"
                    >
                      <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={1.8} stroke="currentColor" className="h-4 w-4">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25" />
                      </svg>
                    </Link>
                  </div>

                  <button
                    type="submit"
                    disabled={!replyText.trim()}
                    title="Kirim pesan"
                    className={`rounded-lg p-1.5 transition-colors cursor-pointer ${
                      replyText.trim()
                        ? 'text-[#EE4D2D] hover:bg-orange-50'
                        : 'text-slate-300 cursor-not-allowed'
                    }`}
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" className="h-4 w-4">
                      <path d="M3.478 2.405a.75.75 0 00-.926.94l2.432 7.905H13.5a.75.75 0 010 1.5H4.984l-2.432 7.905a.75.75 0 00.926.94 60.519 60.519 0 0018.445-8.986.75.75 0 000-1.218A60.517 60.517 0 003.478 2.405z" />
                    </svg>
                  </button>
                </div>
              </form>
            </div>
          )}

          {/* =============================================================== */}
          {/* RIGHT CONVERSATION LIST DRAWER (Always stays visible)           */}
          {/* =============================================================== */}
          <div
            className="fixed inset-y-0 right-0 md:right-14 z-50 flex w-full max-w-[340px] flex-col border-l border-slate-200 bg-white shadow-xl sm:w-[340px]"
            style={{ animation: 'slideInRight 0.2s cubic-bezier(0.16, 1, 0.3, 1)' }}
          >
            <div className="flex h-full flex-col overflow-hidden">
              {/* Header Bar */}
              <div className="flex h-12 shrink-0 items-center justify-between border-b border-slate-200 px-3 bg-white">
                <div className="flex items-center gap-2">
                  <span className="text-base font-black tracking-tight text-[#EE4D2D]">Chat</span>
                  <div className="flex items-center gap-1 rounded-md border border-slate-200 bg-slate-50/70 px-2 py-0.5 text-xs font-semibold text-slate-700">
                    <span className="truncate max-w-[90px]">Chat Pembeli</span>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" className="h-3.5 w-3.5 text-slate-400">
                      <path fillRule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clipRule="evenodd" />
                    </svg>
                  </div>
                </div>

                <div className="flex items-center gap-2">
                  <Link
                    href="/customer-service"
                    onClick={handleClose}
                    className="flex items-center gap-1 text-xs font-semibold text-sky-600 hover:text-sky-700 hover:underline"
                    title="Buka Halaman Customer Service Penuh"
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2} stroke="currentColor" className="h-3.5 w-3.5">
                      <path strokeLinecap="round" strokeLinejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25" />
                    </svg>
                    <span>Webchat</span>
                  </Link>

                  <span className="text-slate-300">|</span>

                  <button
                    type="button"
                    onClick={handleClose}
                    className="p-1 rounded text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer"
                    title="Tutup Panel Chat"
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2.5} stroke="currentColor" className="h-4 w-4">
                      <path strokeLinecap="round" strokeLinejoin="round" d="M11.25 4.5l7.5 7.5-7.5 7.5m-6-15l7.5 7.5-7.5 7.5" />
                    </svg>
                  </button>
                </div>
              </div>

              {/* Search & Channel Pills */}
              <div className="p-2.5 border-b border-slate-100 bg-white">
                <div className="relative">
                  <input
                    type="text"
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder="Cari nama atau pesan..."
                    className="w-full rounded-lg border border-slate-200 bg-slate-50/80 pl-8 pr-3 py-1.5 text-xs text-slate-800 placeholder-slate-400 focus:border-slate-800 focus:bg-white focus:outline-hidden"
                  />
                  <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" strokeWidth={2} stroke="currentColor" className="absolute left-2.5 top-2.5 h-3.5 w-3.5 text-slate-400">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                  </svg>
                </div>

                <div className="mt-2 flex items-center gap-1">
                  <button
                    type="button"
                    onClick={() => setChannelFilter('all')}
                    className={`flex-1 rounded-md py-1 text-center text-[10px] font-bold transition-all cursor-pointer ${
                      channelFilter === 'all'
                        ? 'bg-slate-900 text-white shadow-2xs'
                        : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                    }`}
                  >
                    Semua ({conversations.length})
                  </button>
                  <button
                    type="button"
                    onClick={() => setChannelFilter('shopee')}
                    className={`flex-1 rounded-md py-1 text-center text-[10px] font-bold transition-all cursor-pointer ${
                      channelFilter === 'shopee'
                        ? 'bg-orange-50 text-[#EE4D2D] border border-orange-200'
                        : 'bg-slate-50 text-slate-600 hover:bg-orange-50 hover:text-[#EE4D2D]'
                    }`}
                  >
                    Shopee ({shopeeCount})
                  </button>
                  <button
                    type="button"
                    onClick={() => setChannelFilter('tiktok')}
                    className={`flex-1 rounded-md py-1 text-center text-[10px] font-bold transition-all cursor-pointer ${
                      channelFilter === 'tiktok'
                        ? 'bg-slate-100 text-slate-900 border border-slate-300'
                        : 'bg-slate-50 text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                    }`}
                  >
                    TikTok ({tiktokCount})
                  </button>
                </div>
              </div>

              {/* Tabs: Chat Hari Ini & Semua Chat */}
              <div className="flex border-b border-slate-200 bg-white">
                <button
                  type="button"
                  onClick={() => setTab('today')}
                  className={`flex-1 py-2 text-center text-xs font-bold transition-all cursor-pointer ${
                    tab === 'today'
                      ? 'border-b-2 border-[#EE4D2D] text-[#EE4D2D]'
                      : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  Chat Hari Ini
                </button>
                <button
                  type="button"
                  onClick={() => setTab('all')}
                  className={`flex-1 py-2 text-center text-xs font-bold transition-all cursor-pointer ${
                    tab === 'all'
                      ? 'border-b-2 border-[#EE4D2D] text-[#EE4D2D]'
                      : 'text-slate-600 hover:text-slate-900'
                  }`}
                >
                  Semua Chat
                </button>
              </div>

              {/* Accordion Group List */}
              <div className="flex-1 divide-y divide-slate-100 overflow-y-auto bg-white">
                {renderAccordionSection(
                  'Belum Dibalas',
                  unreadItems,
                  openUnread,
                  () => setOpenUnread((v) => !v),
                  'Tidak ada chat belum dibalas.',
                  true
                )}
                {renderAccordionSection(
                  'Dibalas Otomatis',
                  autoItems,
                  openAuto,
                  () => setOpenAuto((v) => !v),
                  'Tidak ada chat dibalas otomatis Shopee.'
                )}
                {renderAccordionSection(
                  'Dibalas Manual',
                  manualItems,
                  openManual,
                  () => setOpenManual((v) => !v),
                  'Tidak ada chat dibalas manual.'
                )}
              </div>
            </div>
          </div>
        </>
      )}
    </>
  );
}
