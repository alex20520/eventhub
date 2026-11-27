import { ImageResponse } from 'next/og'

export function GET() {
    return new ImageResponse(
        <div
            style={{
                display: 'flex',
                flexDirection: 'column',
                justifyContent: 'space-between',
                width: '100%',
                height: '100%',
                padding: 64,
                color: '#20211d',
                background: '#fffdf8',
            }}
        >
            <div style={{ display: 'flex', fontSize: 52, fontWeight: 700 }}>
                Event<span style={{ color: '#e9572a' }}>Hub</span>
            </div>
            <div style={{ display: 'flex', gap: 24 }}>
                {[
                    ['Meetups', '#d9ed82'],
                    ['Workshops', '#f5b8cb'],
                    ['Conferences', '#a9d7ed'],
                ].map(([title, color]) => (
                    <div
                        key={title}
                        style={{
                            display: 'flex',
                            alignItems: 'flex-end',
                            width: 340,
                            height: 290,
                            padding: 24,
                            borderRadius: 8,
                            background: color,
                            fontSize: 38,
                            fontWeight: 700,
                        }}
                    >
                        {title}
                    </div>
                ))}
            </div>
        </div>,
        { width: 1200, height: 630 },
    )
}
