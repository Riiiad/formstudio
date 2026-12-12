export interface MailpitMessage {
  ID: string;
  MessageID: string;
  From: { Name: string; Address: string };
  To: Array<{ Name: string; Address: string }>;
  ReplyTo?: Array<{ Name: string; Address: string }>;
  Subject: string;
  Created: string;
  Snippet: string;
}

export interface MailpitAttachment {
  PartID: string;
  FileName: string;
  ContentType: string;
  Size: number;
}

export interface MailpitMessageDetail extends MailpitMessage {
  Text: string;
  HTML: string;
  Attachments?: MailpitAttachment[];
}

export class MailpitClient {
  private baseUrl: string;

  constructor(baseUrl?: string) {
    const resolved =
      baseUrl ||
      process.env.MAILPIT_URL ||
      `http://${new URL(process.env.BASE_URL || 'https://core14-formstudio.ddev.site').hostname}:8025`;
    this.baseUrl = resolved.replace(/\/$/, '');
  }

  async clearMessages(): Promise<void> {
    const res = await fetch(`${this.baseUrl}/api/v1/messages`, {
      method: 'DELETE',
    });
    if (!res.ok) {
      throw new Error(`Failed to clear Mailpit messages: ${res.status}`);
    }
  }

  async deleteMessages(ids: string[]): Promise<void> {
    if (ids.length === 0) return;
    await fetch(`${this.baseUrl}/api/v1/messages`, {
      method: 'DELETE',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ IDs: ids }),
    });
  }

  async getMessages(): Promise<MailpitMessage[]> {
    const res = await fetch(`${this.baseUrl}/api/v1/messages`);
    if (!res.ok) {
      throw new Error(`Failed to fetch Mailpit messages: ${res.status}`);
    }
    const data = (await res.json()) as { messages: MailpitMessage[] };
    return data.messages ?? [];
  }

  async getMessageDetail(id: string): Promise<MailpitMessageDetail> {
    const res = await fetch(`${this.baseUrl}/api/v1/message/${id}`);
    if (!res.ok) {
      throw new Error(`Failed to fetch Mailpit message detail ${id}: ${res.status}`);
    }
    return (await res.json()) as MailpitMessageDetail;
  }

  async waitForMessage(
    filter: (msg: MailpitMessage) => boolean,
    timeoutMs = 10000,
    pollIntervalMs = 500
  ): Promise<MailpitMessage> {
    const startTime = Date.now();
    while (Date.now() - startTime < timeoutMs) {
      const messages = await this.getMessages();
      const match = messages.find(filter);
      if (match) {
        return match;
      }
      await new Promise((resolve) => setTimeout(resolve, pollIntervalMs));
    }
    throw new Error(`Timed out after ${timeoutMs}ms waiting for matching email in Mailpit.`);
  }
}
