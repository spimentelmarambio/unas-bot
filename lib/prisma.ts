import { PrismaClient } from "./generated/prisma/client";
import { PrismaNeonHttp } from "@prisma/adapter-neon";

const globalForPrisma = globalThis as unknown as { prisma?: PrismaClient };

// HTTP adapter (stateless, one request per query) instead of the WebSocket
// pool adapter - the WS pool holds a persistent connection open per warm
// serverless instance, which keeps Neon's shared compute (this app shares
// a Neon project with Lukas) from ever autosuspending, quietly burning
// through the monthly compute-hour quota. No code here uses
// prisma.$transaction(), so there's no need for a second WS-backed client.
const adapter = new PrismaNeonHttp(process.env.DATABASE_URL!, {});

export const prisma = globalForPrisma.prisma ?? new PrismaClient({ adapter });

if (process.env.NODE_ENV !== "production") {
  globalForPrisma.prisma = prisma;
}
